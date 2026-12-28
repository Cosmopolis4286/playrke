<?php

namespace App\Services\User;

use App\Models\User;
use App\Models\UserLevel;
use App\Models\XpTransaction;
use App\Services\NotificationService;
use App\Support\ShortCache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class UserLevelService
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {
    }

    /**
     * Suma XP al usuario de forma atómica y la deja registrada en xp_transactions.
     *
     * La fila de nivel se bloquea (lockForUpdate) durante la lectura-suma-guardado: antes dos procesos que daban
     * XP a la vez al mismo jugador se pisaban (en una prueba con 4 procesos se perdió el 62 % del XP). $source
     * clasifica el origen para el historial, las métricas y el tope diario opcional (config/levels.php).
     *
     * @return array<string, mixed>
     */
    public function addXpToUser(User $user, int $amount, ?string $reason = null, string $source = XpTransaction::SOURCE_OTHER) : array
    {
        if ($amount <= 0) {
            return ['success' => false, 'message' => 'XP amount must be positive', 'leveled_up' => false];
        }

        $granted = $this->applyDailyCap($user, $source, $amount);
        if ($granted <= 0) {
            return ['success' => false, 'message' => 'Daily XP cap reached for this source', 'leveled_up' => false, 'capped' => true];
        }

        try {
            $result = DB::transaction(function() use ($user, $granted, $reason, $source) {
                $userLevel = $this->lockedLevel($user);
                $previousLevel = $userLevel->current_level;
                $leveledUp = $userLevel->addXp($granted);

                $this->recordTransaction($user, $userLevel, $granted, $source, $reason);

                return [
                    'success' => true,
                    'message' => 'XP added successfully',
                    'leveled_up' => $leveledUp,
                    'previous_level' => $previousLevel,
                    'new_level' => $userLevel->current_level,
                    'xp_added' => $granted,
                    'current_xp' => $userLevel->current_xp,
                    'total_xp' => $userLevel->total_xp,
                    'xp_to_next_level' => $userLevel->xp_to_next_level,
                    'progress_percentage' => $userLevel->progress_percentage,
                ];
            });
        } catch (Throwable $e) {
            return ['success' => false, 'message' => 'Failed to add XP: ' . $e->getMessage(), 'leveled_up' => false];
        }

        if ($result['leveled_up']) {
            try {
                $this->notificationService->createLevelUpNotification($user->id, $result['new_level'], $result['total_xp']);
            } catch (Throwable $e) {
                Log::warning('UserLevelService: fallo al notificar subida de nivel.', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    public function calculateXpReward(string $action, array $context = []) : int
    {
        $baseRewards = [
            'daily_login' => 10,
            'game_played' => 25,
            'game_won' => 100,
            'referral_signup' => 500,
            'external_player_conversion' => 300,
            'profile_completed' => 50,
            'first_game' => 100,
            'first_trivia_after_bingo' => 150,
            'streak_7_days' => 200,
            'streak_30_days' => 1000,
        ];

        $baseReward = $baseRewards[$action] ?? 0;

        if (isset($context['multiplier'])) {
            $baseReward = (int) ($baseReward * $context['multiplier']);
        }

        if (isset($context['bonus'])) {
            $baseReward += $context['bonus'];
        }

        return max(0, $baseReward);
    }

    public function createLevelForUser(User $user) : UserLevel
    {
        return $user->getOrCreateLevel();
    }

    /**
     * Ranking por XP total: solo username y nivel (nunca nombre real ni foto), máx. 100 filas y en caché.
     *
     * @return list<array{username: string, level: int, total_xp: int}>
     */
    public function getLeaderboard(int $limit = 10) : array
    {
        $limit = max(1, min($limit, 100));

        return ShortCache::remember("levels:leaderboard:{$limit}", (int) config('levels.leaderboard_cache_seconds', 60), function() use ($limit) {
            return UserLevel::query()
                ->join('users', 'users.id', '=', 'user_levels.user_id')
                ->orderByDesc('user_levels.total_xp')
                ->limit($limit)
                ->get(['users.username', 'user_levels.current_level', 'user_levels.total_xp'])
                ->map(fn ($r) => ['username' => (string) $r->username, 'level' => (int) $r->current_level, 'total_xp' => (int) $r->total_xp])
                ->all();
        });
    }

    /** Estado de nivel del usuario. No escribe: sin fila todavía devuelve el estado inicial. */
    public function getUserLevelInfo(User $user) : array
    {
        $userLevel = $user->userLevel;

        if (! $userLevel) {
            return [
                'level' => 1,
                'current_xp' => 0,
                'total_xp' => 0,
                'xp_to_next_level' => 1000,
                'xp_needed_for_next_level' => 1000,
                'progress_percentage' => 0.0,
                'leveled_up_at' => null,
            ];
        }

        return [
            'level' => $userLevel->current_level,
            'current_xp' => $userLevel->current_xp,
            'total_xp' => $userLevel->total_xp,
            'xp_to_next_level' => $userLevel->xp_to_next_level,
            'xp_needed_for_next_level' => $userLevel->xp_needed_for_next_level,
            'progress_percentage' => $userLevel->progress_percentage,
            'leveled_up_at' => $userLevel->leveled_up_at?->toISOString(),
        ];
    }

    /**
     * Revierte XP (reversión de un premio): único camino para restar. Puede bajar de nivel y nunca deja menos de
     * 0 XP ni del nivel 1. Atómico y registrado en xp_transactions (cantidad negativa, origen "revert").
     */
    public function revertXp(User $user, int $amount, string $reason) : array
    {
        return DB::transaction(function() use ($user, $amount, $reason) {
            $userLevel = $this->lockedLevel($user);
            $previousLevel = $userLevel->current_level;
            $before = $userLevel->total_xp;
            $dropped = $userLevel->removeXp($amount);

            // Se registra lo realmente restado (puede ser menos que $amount si no había tanto XP).
            if ($before !== $userLevel->total_xp) {
                $this->recordTransaction($user, $userLevel, $userLevel->total_xp - $before, XpTransaction::SOURCE_REVERT, $reason);
            }

            Log::info('XP revertido: ' . $reason, [
                'user_id' => $user->id,
                'causer_id' => Auth::id(),
                'xp_amount' => -$amount,
                'previous_level' => $previousLevel,
                'new_level' => $userLevel->current_level,
                'total_xp' => $userLevel->total_xp,
            ]);

            return ['dropped_level' => $dropped, 'new_level' => $userLevel->current_level, 'total_xp' => $userLevel->total_xp];
        });
    }

    /** Aplica el tope diario por origen (config/levels.php, desactivado por defecto) y devuelve el XP a conceder. */
    private function applyDailyCap(User $user, string $source, int $amount) : int
    {
        $cap = config("levels.daily_cap_by_source.{$source}");
        if (! $cap || $cap <= 0) {
            return $amount;
        }

        $today = (int) XpTransaction::where('user_id', $user->id)->where('source', $source)
            ->where('amount', '>', 0)->where('created_at', '>=', now()->startOfDay())->sum('amount');

        return max(0, min($amount, (int) $cap - $today));
    }

    /** Fila de nivel del usuario bloqueada para escritura (se crea si no existe). */
    private function lockedLevel(User $user) : UserLevel
    {
        $user->getOrCreateLevel();
        $locked = UserLevel::where('user_id', $user->id)->lockForUpdate()->first();
        $user->setRelation('userLevel', $locked);

        return $locked;
    }

    private function recordTransaction(User $user, UserLevel $userLevel, int $amount, string $source, ?string $reason) : void
    {
        XpTransaction::create([
            'user_id' => $user->id,
            'amount' => $amount,
            'source' => $source,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'total_after' => $userLevel->total_xp,
            'level_after' => $userLevel->current_level,
            'causer_id' => Auth::id(),
        ]);
    }
}
