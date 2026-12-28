<?php

namespace App\Services\Achievements;

use App\Models\GameParticipation;
use App\Models\User;

/**
 * Valores reales del jugador contra los que se comparan los requisitos de los logros.
 *
 * Los accesores del modelo (games_played_count, total_winnings…) consultan la base de datos en cada
 * lectura y el evaluador los leía una vez por logro: 14 consultas por chequeo. Aquí cada métrica se
 * calcula como mucho una vez por instancia, y solo si algún logro la necesita.
 */
final class UserAchievementMetrics
{
    /** @var array<string, int|float> */
    private array $memo = [];

    public function __construct(private readonly User $user)
    {
    }

    public function value(string $type) : float
    {
        return match ($type) {
            'games_played', 'first_game' => (float) $this->participations()['played'],
            'games_won', 'first_win' => (float) $this->participations()['won'],
            'total_winnings' => $this->remember('winnings', fn () => $this->user->total_winnings),
            'login_streak' => (float) $this->user->login_streak_days,
            'level_reached' => $this->remember('level', fn () => $this->user->getCurrentLevel()),
            'referrals' => $this->remember('referrals', fn () => $this->user->referrals()->whereNotNull('email_verified_at')->count()),
            default => 0.0,
        };
    }

    /** @return array{played: int, won: int} */
    private function participations() : array
    {
        return $this->memo['participations'] ??= (function() {
            $row = GameParticipation::where('user_id', $this->user->id)
                ->selectRaw('COUNT(*) AS played, COALESCE(SUM(CASE WHEN won THEN 1 ELSE 0 END), 0) AS won')
                ->first();

            return ['played' => (int) ($row->played ?? 0), 'won' => (int) ($row->won ?? 0)];
        })();
    }

    private function remember(string $key, callable $resolver) : float
    {
        return (float) ($this->memo[$key] ??= $resolver());
    }
}
