<?php

namespace App\Services\User;

use App\Models\User;
use App\Models\UserLevel;
use App\Services\NotificationService;
use Exception;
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

    public function addXpToUser(User $user, int $amount, ?string $reason = null) : array
    {
        if ($amount <= 0) {
            return [
                'success' => false,
                'message' => 'XP amount must be positive',
                'leveled_up' => false,
            ];
        }

        DB::beginTransaction();

        try {
            $userLevel = $user->getOrCreateLevel();
            $previousLevel = $userLevel->current_level;
            $leveledUp = $userLevel->addXp($amount);

            $result = [
                'success' => true,
                'message' => 'XP added successfully',
                'leveled_up' => $leveledUp,
                'previous_level' => $previousLevel,
                'new_level' => $userLevel->current_level,
                'xp_added' => $amount,
                'current_xp' => $userLevel->current_xp,
                'total_xp' => $userLevel->total_xp,
                'xp_to_next_level' => $userLevel->xp_to_next_level,
                'progress_percentage' => $userLevel->progress_percentage,
            ];

            if ($reason) {
                $this->logXpTransaction($user, $userLevel, $amount, $reason, $leveledUp);
            }

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();

            return [
                'success' => false,
                'message' => 'Failed to add XP: ' . $e->getMessage(),
                'leveled_up' => false,
            ];
        }

        if ($leveledUp) {
            try {
                $this->notificationService->createLevelUpNotification(
                    $user->id,
                    $result['new_level'],
                    $result['total_xp'],
                );
            } catch (Throwable $e) {
                Log::warning('UserLevelService: fallo al notificar subida de nivel.', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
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
        if ($user->userLevel) {
            return $user->userLevel;
        }

        return UserLevel::createForUser($user);
    }

    public function getLeaderboard(int $limit = 10, string $sortBy = 'total_xp') : array
    {
        $query = UserLevel::with('user:id,username,first_name,last_name,profile_photo_url');

        switch ($sortBy) {
            case 'level':
                $query->orderBy('current_level', 'desc')
                    ->orderBy('total_xp', 'desc');

                break;
            case 'current_xp':
                $query->orderBy('current_xp', 'desc')
                    ->orderBy('current_level', 'desc');

                break;
            default:
                $query->orderBy('total_xp', 'desc')
                    ->orderBy('current_level', 'desc');
        }

        return $query->limit($limit)->get()->map(function($userLevel) {
            return [
                'user' => [
                    'id' => $userLevel->user->id,
                    'username' => $userLevel->user->username,
                    'full_name' => $userLevel->user->full_name,
                    'profile_photo_url' => $userLevel->user->profile_photo_url,
                ],
                'level' => $userLevel->current_level,
                'current_xp' => $userLevel->current_xp,
                'total_xp' => $userLevel->total_xp,
                'progress_percentage' => $userLevel->progress_percentage,
                'rank' => null,
            ];
        })->toArray();
    }

    public function getUserLevelInfo(User $user) : array
    {
        $userLevel = $user->getOrCreateLevel();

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

    public function removeXpFromUser(User $user, int $amount, ?string $reason = null) : array
    {
        if ($amount <= 0) {
            return [
                'success' => false,
                'message' => 'XP amount must be positive',
            ];
        }

        $userLevel = $user->getOrCreateLevel();

        if ($userLevel->current_xp < $amount) {
            return [
                'success' => false,
                'message' => 'Insufficient XP',
            ];
        }

        DB::beginTransaction();

        try {
            $userLevel->current_xp -= $amount;
            $userLevel->total_xp = max(0, $userLevel->total_xp - $amount);
            $userLevel->save();

            $result = [
                'success' => true,
                'message' => 'XP removed successfully',
                'xp_removed' => $amount,
                'current_xp' => $userLevel->current_xp,
                'total_xp' => $userLevel->total_xp,
                'progress_percentage' => $userLevel->progress_percentage,
            ];

            if ($reason) {
                $this->logXpTransaction($user, $userLevel, -$amount, $reason, false);
            }

            DB::commit();

            return $result;
        } catch (Exception $e) {
            DB::rollBack();

            return [
                'success' => false,
                'message' => 'Failed to remove XP: ' . $e->getMessage(),
            ];
        }
    }

    public function resetUserLevel(User $user) : array
    {
        DB::beginTransaction();

        try {
            $userLevel = $user->userLevel;

            if ($userLevel) {
                $userLevel->delete();
            }

            $newLevel = $this->createLevelForUser($user);

            DB::commit();

            return [
                'success' => true,
                'message' => 'User level reset successfully',
                'new_level' => $newLevel->current_level,
                'current_xp' => $newLevel->current_xp,
                'total_xp' => $newLevel->total_xp,
            ];
        } catch (Exception $e) {
            DB::rollBack();

            return [
                'success' => false,
                'message' => 'Failed to reset user level: ' . $e->getMessage(),
            ];
        }
    }

    /** Resta XP con motivo (reversión de premios). Lanza si falla para que lo llame dentro de una transacción. */
    public function revertXp(User $user, int $amount, string $reason) : array
    {
        $userLevel = $user->getOrCreateLevel();
        $previousLevel = $userLevel->current_level;
        $dropped = $userLevel->removeXp($amount);

        Log::info('XP revertido: ' . $reason, [
            'user_id' => $user->id,
            'causer_id' => Auth::id(),
            'xp_amount' => -$amount,
            'previous_level' => $previousLevel,
            'new_level' => $userLevel->current_level,
            'total_xp' => $userLevel->total_xp,
        ]);

        return ['dropped_level' => $dropped, 'new_level' => $userLevel->current_level, 'total_xp' => $userLevel->total_xp];
    }

    private function logXpTransaction(User $user, UserLevel $userLevel, int $amount, string $reason, bool $leveledUp) : void
    {
        // spatie/laravel-activitylog no está instalado: activity() no existe y
        // lanzaba \Error (no Exception), que escapaba del catch y dejaba la
        // transacción abierta — ningún XP con motivo se otorgaba.
        Log::info('XP transaction: ' . $reason, [
            'user_id' => $user->id,
            'causer_id' => Auth::id(),
            'xp_amount' => $amount,
            'leveled_up' => $leveledUp,
            'new_level' => $userLevel->current_level,
            'total_xp' => $userLevel->total_xp,
        ]);
    }
}
