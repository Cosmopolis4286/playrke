<?php

namespace App\Services;

use App\Models\Achievement;
use App\Models\GameParticipation;
use App\Models\User;
use App\Models\UserAchievement;
use App\Services\Achievements\UserAchievementMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AchievementService
{
    public function __construct(
        private readonly NotificationService $notificationService,
    ) {
    }

    /**
     * Verificar y desbloquear logros.
     *
     * $context solo debe venir de código de servidor (fin de partida, racha de login): los logros
     * 'custom' se deciden con él, así que el endpoint HTTP nunca lo reenvía. Cada logro se reclama de
     * forma atómica y por separado: un choque con otra petición concurrente (índice único) o un fallo
     * en uno no deshace los demás.
     */
    public function checkAndUnlockAchievements(User $user, array $context = []) : array
    {
        $unlocked = DB::table('user_achievements')->where('user_id', $user->id)->pluck('achievement_id')->all();

        $pending = Achievement::activeCached()->reject(fn (Achievement $a) => in_array((string) $a->id, array_map('strval', $unlocked), true));

        if ($pending->isEmpty()) {
            return [];
        }

        $metrics = new UserAchievementMetrics($user);
        $unlockedAchievements = [];

        foreach ($pending as $achievement) {
            try {
                if (! $this->shouldUnlockAchievement($user, $achievement, $context, $metrics)) {
                    continue;
                }

                $userAchievement = $achievement->unlockForUser($user);
                if ($userAchievement === null) {
                    continue; // otra petición lo desbloqueó primero
                }

                $unlockedAchievements[] = ['achievement' => $achievement, 'user_achievement' => $userAchievement];
            } catch (Throwable $e) {
                Log::warning('AchievementService: fallo al desbloquear un logro.', [
                    'user_id' => $user->id,
                    'achievement' => $achievement->code,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Solo se notifica lo que esta llamada desbloqueó (el desbloqueo es atómico), así que no hay avisos duplicados.
        foreach ($unlockedAchievements as $unlockedItem) {
            try {
                $a = $unlockedItem['achievement'];
                $this->notificationService->createAchievementUnlockedNotification($user->id, $a->code, $a->name, $a->xp_reward);
            } catch (Throwable $e) {
                Log::warning('AchievementService: fallo al notificar logro desbloqueado.', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $unlockedAchievements;
    }

    /** Logros de una categoría con el progreso del usuario. */
    public function getAchievementsByCategory(User $user, string $category) : array
    {
        return array_values(array_filter(
            $this->getAllAchievementsWithProgress($user),
            fn (array $a) => ($a['category'] ?? null) === $category,
        ));
    }

    /**
     * Todos los logros activos con el progreso real del usuario (también de los bloqueados). Los ocultos
     * sin desbloquear no revelan nombre, descripción ni requisito.
     */
    public function getAllAchievementsWithProgress(User $user) : array
    {
        $unlockedMap = UserAchievement::where('user_id', $user->id)->get(['achievement_id', 'unlocked_at', 'is_seen'])->keyBy(fn ($r) => (string) $r->achievement_id);
        $metrics = new UserAchievementMetrics($user);

        return Achievement::activeCached()->map(function(Achievement $a) use ($unlockedMap, $metrics) {
            $row = $unlockedMap->get((string) $a->id);
            $isUnlocked = $row !== null;
            $target = max(1, (int) $a->getRequiredTotal());
            $type = $a->requirements['type'] ?? 'count';
            $current = $isUnlocked ? $target : (int) min($target, floor($metrics->value($type)));
            $masked = $a->is_hidden && ! $isUnlocked;

            return [
                'id' => $a->id,
                'code' => $masked ? null : $a->code,
                'name' => $masked ? '???' : $a->name,
                'description' => $masked ? 'Logro oculto: sigue jugando para descubrirlo.' : $a->description,
                'icon' => $masked ? null : $a->icon_url,
                'badge_color' => $masked ? 'gray' : $a->badge_color,
                'badge_style' => $masked ? 'bg-gray-500' : $a->badge_style,
                'xp_reward' => $a->xp_reward,
                'category' => $a->category,
                'is_hidden' => $a->is_hidden,
                'requirements' => $masked ? null : $a->requirements,
                'progress' => [
                    'is_unlocked' => $isUnlocked,
                    'current' => $masked ? 0 : $current,
                    'total' => $target,
                    'percentage' => $masked ? 0 : round($current / $target * 100, 1),
                    'unlocked_at' => $row?->unlocked_at,
                ],
                'is_unlocked' => $isUnlocked,
                'unlocked_at' => $row?->unlocked_at,
            ];
        })->values()->all();
    }

    /** Logros desbloqueados del usuario (más recientes primero). */
    public function getUnlockedAchievements(User $user) : array
    {
        return $this->getUserAchievements($user);
    }

    public function getUnseenAchievements(User $user) : array
    {
        return array_values(array_filter($this->getUserAchievements($user), fn (array $a) => ! $a['is_seen']));
    }

    public function getUserAchievements(User $user) : array
    {
        return Achievement::query()
            ->join('user_achievements', 'user_achievements.achievement_id', '=', 'achievements.id')
            ->where('user_achievements.user_id', $user->id)
            ->orderByDesc('user_achievements.unlocked_at')
            ->get(['achievements.*', 'user_achievements.unlocked_at as ua_unlocked_at', 'user_achievements.is_seen as ua_is_seen'])
            ->map(fn (Achievement $a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'description' => $a->description,
                'icon' => $a->icon_url,
                'badge_color' => $a->badge_color,
                'badge_style' => $a->badge_style,
                'xp_reward' => $a->xp_reward,
                'category' => $a->category,
                'unlocked_at' => $a->ua_unlocked_at,
                'is_seen' => (bool) $a->ua_is_seen,
            ])->all();
    }

    /** Estadísticas con una sola consulta a la BD (las definiciones salen de caché). */
    public function getUserAchievementStats(User $user) : array
    {
        $definitions = Achievement::activeCached();
        $unlocked = UserAchievement::where('user_id', $user->id)->get(['achievement_id', 'is_seen'])->keyBy(fn ($r) => (string) $r->achievement_id);

        $total = $definitions->count();
        $mine = $definitions->filter(fn (Achievement $a) => $unlocked->has((string) $a->id));

        $categoryStats = [];
        foreach ($definitions->groupBy('category') as $category => $items) {
            $done = $items->filter(fn (Achievement $a) => $unlocked->has((string) $a->id))->count();
            $categoryStats[$category] = [
                'total' => $items->count(),
                'unlocked' => $done,
                'percentage' => $items->count() > 0 ? round($done / $items->count() * 100, 1) : 0,
            ];
        }

        return [
            'total_achievements' => $total,
            'unlocked_count' => $mine->count(),
            'unseen_count' => $unlocked->where('is_seen', false)->count(),
            'completion_percentage' => $total > 0 ? round($mine->count() / $total * 100, 1) : 0,
            'total_xp_from_achievements' => (int) $mine->sum('xp_reward'),
            'categories' => $categoryStats,
        ];
    }

    /** Marca como vistos SOLO los logros de este usuario (antes la consulta no filtraba por usuario). */
    public function markAchievementsAsSeen(User $user, ?array $achievementIds = null) : int
    {
        return UserAchievement::where('user_id', $user->id)
            ->where('is_seen', false)
            ->when($achievementIds, fn ($q) => $q->whereIn('achievement_id', $achievementIds))
            ->update(['is_seen' => true]);
    }

    public function markAllAchievementsAsSeen(User $user) : int
    {
        return $this->markAchievementsAsSeen($user);
    }

    public function unlockAchievement(User $user, string $achievementCode) : ?UserAchievement
    {
        $achievement = Achievement::where('code', $achievementCode)->first();

        return $achievement ? $achievement->unlockForUser($user) : null;
    }

    /**
     * Verificar requisitos personalizados por código de logro.
     *
     * $context viene de GameCompletionService::reportParticipation() (o de
     * LoginStreakService, sin datos de partida): siempre trae 'game'/'won'/'at'
     * cuando se dispara desde una partida; 'lucky_winner_last_call' solo lo
     * informa BingoDrawService al ganador.
     */
    private function checkCustomRequirement(User $user, Achievement $achievement, array $context) : bool
    {
        return match ($achievement->code) {
            // Ganó con el número que se acababa de cantar (última llamada del sorteo).
            'lucky_winner' => ! empty($context['won'])
                && ($context['game'] ?? null) === GameParticipation::GAME_BINGO
                && ! empty($context['lucky_winner_last_call']),

            // Jugó (ganó o no) una partida antes de las 6:00 AM (hora del servidor, UTC).
            'early_bird' => isset($context['game'], $context['at'])
                && $context['at'] instanceof Carbon
                && (int) $context['at']->format('H') < 6,

            // Jugó (ganó o no) una partida entre 00:00 y 01:59 (hora del servidor,
            // UTC) — rango acotado para no solaparse por completo con early_bird.
            'night_owl' => isset($context['game'], $context['at'])
                && $context['at'] instanceof Carbon
                && (int) $context['at']->format('H') < 2,

            // Logros propios de Stop: StopRewardsService informa en `stop` las victorias y STOPs acumulados y si la partida fue perfecta.
            'stop_champion' => ($context['game'] ?? null) === GameParticipation::GAME_STOP && (int) ($context['stop']['wins'] ?? 0) >= 1,
            'stop_king' => ($context['game'] ?? null) === GameParticipation::GAME_STOP && (int) ($context['stop']['wins'] ?? 0) >= 5,
            'stop_legend' => ($context['game'] ?? null) === GameParticipation::GAME_STOP && (int) ($context['stop']['wins'] ?? 0) >= 25,
            'stop_quick_finger' => ($context['game'] ?? null) === GameParticipation::GAME_STOP && (int) ($context['stop']['stops'] ?? 0) >= 10,
            'stop_perfect_game' => ($context['game'] ?? null) === GameParticipation::GAME_STOP && ! empty($context['stop']['perfect']),

            default => false,
        };
    }

    private function shouldUnlockAchievement(User $user, Achievement $achievement, array $context, UserAchievementMetrics $metrics) : bool
    {
        $requirements = $achievement->requirements;
        $type = $requirements['type'] ?? 'count';
        $target = max(1, (int) ($requirements['target'] ?? 1));

        return match ($type) {
            'first_game', 'first_win' => $metrics->value($type) >= 1,
            'games_played', 'games_won', 'total_winnings', 'login_streak', 'level_reached', 'referrals' => $metrics->value($type) >= $target,
            'custom' => $this->checkCustomRequirement($user, $achievement, $context),
            default => false,
        };
    }
}
