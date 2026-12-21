<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Models\PlayerGamingLimit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Juego responsable: límites de gasto (diario/semanal/mensual, USD) y autoexclusión.
 *
 * - Bajar un límite (o ponerlo por primera vez) rige de inmediato.
 * - Subirlo o quitarlo queda pendiente y rige a las 24 h (enfriamiento).
 * - La autoexclusión solo se puede ampliar, nunca acortar.
 * - El gasto se calcula de los lotes de compra directa (`seller_type = USER`) vigentes
 *   en USD; las salas DEMO no cuentan (su importe es 0).
 */
final class ResponsibleGamingService
{
    public const COOLDOWN_HOURS = 24;

    /** Duraciones de autoexclusión permitidas, en días. */
    public const EXCLUSION_DAYS = [1, 7, 30, 90, 180, 365];

    /**
     * Valida una compra de `$amountUsd`. Lanza si el jugador está autoexcluido o la
     * compra superaría algún límite vigente.
     */
    public function assertCanSpend(string $userId, float $amountUsd) : void
    {
        $row = $this->row($userId);
        if ($row === null) {
            return;
        }

        if ($row->self_excluded_until !== null && $row->self_excluded_until->isFuture()) {
            throw BingoCardGenerateException::selfExcluded($row->self_excluded_until->toDateString());
        }

        foreach ($this->windows() as $period => $since) {
            $limit = $row->{PlayerGamingLimit::PERIODS[$period]};
            if ($limit === null) {
                continue;
            }

            $spent = $this->spentSince($userId, $since);
            if ($spent + $amountUsd > (float) $limit + 0.0001) {
                throw BingoCardGenerateException::spendingLimitExceeded($period, (float) $limit, $spent);
            }
        }
    }

    /**
     * Estado para el jugador: límites vigentes, cambios pendientes, gasto del
     * periodo y autoexclusión.
     */
    public function state(string $userId) : array
    {
        $row = $this->row($userId);
        $state = [
            'limits' => [], 'spent' => [], 'pending' => null, 'pending_effective_at' => null,
            'self_excluded_until' => null, 'cooldown_hours' => self::COOLDOWN_HOURS,
            'exclusion_days' => self::EXCLUSION_DAYS,
        ];

        foreach ($this->windows() as $period => $since) {
            $limit = $row?->{PlayerGamingLimit::PERIODS[$period]};
            $state['limits'][$period] = $limit !== null ? (float) $limit : null;
            $state['spent'][$period] = round($this->spentSince($userId, $since), 2);
        }

        if ($row !== null) {
            $state['pending'] = $row->pending_limits ?: null;
            $state['pending_effective_at'] = $row->pending_effective_at?->toIso8601String();
            if ($row->self_excluded_until !== null && $row->self_excluded_until->isFuture()) {
                $state['self_excluded_until'] = $row->self_excluded_until->toIso8601String();
            }
        }

        return $state;
    }

    /**
     * Cambia los límites. `$limits` trae solo los periodos a tocar; null = quitar.
     * Devuelve el estado resultante.
     *
     * @param array<string, float|int|null> $limits
     */
    public function setLimits(string $userId, array $limits) : array
    {
        DB::transaction(function() use ($userId, $limits) {
            $row = PlayerGamingLimit::where('user_id', $userId)->lockForUpdate()->first()
                ?? new PlayerGamingLimit(['user_id' => $userId]);
            $this->applyPending($row);

            $pending = (array) ($row->pending_limits ?? []);
            foreach ($limits as $period => $new) {
                $column = PlayerGamingLimit::PERIODS[$period] ?? null;
                if ($column === null) {
                    continue;
                }
                $new = $new === null ? null : round((float) $new, 2);
                $current = $row->{$column} !== null ? (float) $row->{$column} : null;

                if ($new === $current) {
                    unset($pending[$period]);

                    continue;
                }

                // Más restrictivo (primer límite o menor): rige ya. Si no, espera el enfriamiento.
                if ($new !== null && ($current === null || $new < $current)) {
                    $row->{$column} = $new;
                    unset($pending[$period]);
                } else {
                    $pending[$period] = $new;
                }
            }

            $row->pending_limits = $pending ?: null;
            $row->pending_effective_at = $pending ? ($row->pending_effective_at ?? now()->addHours(self::COOLDOWN_HOURS)) : null;
            $row->save();
        });

        return $this->state($userId);
    }

    /** Autoexclusión por `$days` días (solo se puede ampliar). */
    public function selfExclude(string $userId, int $days) : array
    {
        $until = now()->addDays($days);

        DB::transaction(function() use ($userId, $until) {
            $row = PlayerGamingLimit::where('user_id', $userId)->lockForUpdate()->first()
                ?? new PlayerGamingLimit(['user_id' => $userId]);

            if ($row->self_excluded_until === null || $until->gt($row->self_excluded_until)) {
                $row->self_excluded_until = $until;
                $row->self_excluded_at = now();
                $row->save();
            }
        });

        return $this->state($userId);
    }

    /** Aplica y limpia los cambios pendientes cuyo enfriamiento terminó. */
    private function applyPending(PlayerGamingLimit $row) : void
    {
        if (empty($row->pending_limits) || $row->pending_effective_at === null || $row->pending_effective_at->isFuture()) {
            return;
        }

        foreach ((array) $row->pending_limits as $period => $value) {
            $column = PlayerGamingLimit::PERIODS[$period] ?? null;
            if ($column !== null) {
                $row->{$column} = $value;
            }
        }
        $row->pending_limits = null;
        $row->pending_effective_at = null;
        if ($row->exists) {
            $row->save();
        }
    }

    private function row(string $userId) : ?PlayerGamingLimit
    {
        $row = PlayerGamingLimit::where('user_id', $userId)->first();
        if ($row !== null) {
            $this->applyPending($row);
        }

        return $row;
    }

    private function spentSince(string $userId, Carbon $since) : float
    {
        return (float) DB::table('bingo_card_lots')
            ->where('user_id', $userId)
            ->where('seller_type', 'USER')
            ->where('status', 'ACTIVE')
            ->where('created_at', '>=', $since)
            ->value(DB::raw('COALESCE(SUM(sale_amount / NULLIF(exchange_rate, 0)), 0)'));
    }

    /** @return array<string, Carbon> */
    private function windows() : array
    {
        return [
            'daily' => now()->startOfDay(),
            'weekly' => now()->startOfWeek(),
            'monthly' => now()->startOfMonth(),
        ];
    }
}
