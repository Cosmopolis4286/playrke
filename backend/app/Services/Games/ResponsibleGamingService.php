<?php

declare(strict_types=1);

namespace App\Services\Games;

use App\Domains\Games\Bingo\Exceptions\Card\BingoCardGenerateException;
use App\Models\PlayerGamingLimit;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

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

    public function assertCanSpend(string $userId, float $amountUsd) : void
    {
        $violation = $this->violation($userId, $amountUsd);

        if ($violation === null) {
            return;
        }

        throw $violation['type'] === 'self_excluded'
            ? BingoCardGenerateException::selfExcluded($violation['until'])
            : BingoCardGenerateException::spendingLimitExceeded($violation['period'], $violation['limit'], $violation['spent']);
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
            'exclusion_days' => self::EXCLUSION_DAYS, 'spent_by_game' => [],
        ];

        foreach ($this->windows() as $period => $since) {
            $limit = $row?->{PlayerGamingLimit::PERIODS[$period]};
            $state['limits'][$period] = $limit !== null ? (float) $limit : null;
            $byGame = $this->spentByGameSince($userId, $since);
            $state['spent'][$period] = round(array_sum($byGame), 2);
            $state['spent_by_game'][$period] = array_map(fn (float $v) => round($v, 2), $byGame);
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
     * Qué regla frenaría un gasto de `$amountUsd` (null si puede gastar). Lo comparten Bingo y Trivia; cada
     * juego lo traduce a su propio error.
     *
     * @return array{type: 'self_excluded', until: string}|array{type: 'limit_exceeded', period: string, limit: float, spent: float}|null
     */
    public function violation(string $userId, float $amountUsd) : ?array
    {
        $row = $this->row($userId);
        if ($row === null) {
            return null;
        }

        if ($row->self_excluded_until !== null && $row->self_excluded_until->isFuture()) {
            return ['type' => 'self_excluded', 'until' => $row->self_excluded_until->toDateString()];
        }

        foreach ($this->windows() as $period => $since) {
            $limit = $row->{PlayerGamingLimit::PERIODS[$period]};
            if ($limit === null) {
                continue;
            }

            $spent = $this->spentSince($userId, $since);
            if ($spent + $amountUsd > (float) $limit + 0.0001) {
                return ['type' => 'limit_exceeded', 'period' => $period, 'limit' => (float) $limit, 'spent' => $spent];
            }
        }

        return null;
    }

    /**
     * Valida una compra de `$amountUsd`. Lanza si el jugador está autoexcluido o la
     * compra superaría algún límite vigente.
     */
    /**
     * Serializa los gastos de un mismo jugador. La comprobación de límites lee el gasto del periodo y el cobro
     * ocurre después: sin esto, compras en paralelo (dos salas, dos pestañas) pasaban la comprobación a la vez
     * y juntas superaban el tope. Bingo y Trivia comparten el mismo candado porque comparten el mismo tope.
     *
     * @template T
     *
     * @param callable(): T         $callback
     * @param callable(): Throwable $busy     error a lanzar si otro gasto del jugador no termina a tiempo
     *
     * @return T
     */
    public function withSpendingLock(string $userId, callable $callback, callable $busy) : mixed
    {
        try {
            return Cache::lock('responsible-gaming:spend:' . $userId, 30)->block((int) config('bingo.responsible_gaming_lock_wait_seconds', 10), $callback);
        } catch (LockTimeoutException) {
            throw $busy();
        }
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

    /**
     * Gasto del periodo por juego, en USD. Trivia suma las inscripciones de pago vigentes (no abandonadas ni
     * reembolsadas, de salas no canceladas) con el importe convertido al pagar (`paid_amount_usd`).
     *
     * @return array{bingo: float, trivia: float}
     */
    private function spentByGameSince(string $userId, Carbon $since) : array
    {
        $bingo = (float) DB::table('bingo_card_lots')
            ->where('user_id', $userId)
            ->where('seller_type', 'USER')
            ->where('status', 'ACTIVE')
            ->where('created_at', '>=', $since)
            ->value(DB::raw('COALESCE(SUM(sale_amount / NULLIF(exchange_rate, 0)), 0)'));

        $trivia = (float) DB::connection('pgsql_trivia')->table('trivia_participants as p')
            ->join('trivia_rooms as r', 'r.id', '=', 'p.room_id')
            ->where('p.user_id', $userId)
            ->whereNull('p.deleted_at')
            ->where('p.paid_amount', '>', 0)
            ->where('p.status', '!=', 'abandoned')
            ->whereNotIn('r.status', ['cancelled', 'cancelling'])
            ->where('p.registered_at', '>=', $since)
            ->sum(DB::raw('COALESCE(p.paid_amount_usd, 0)'));

        return ['bingo' => $bingo, 'trivia' => $trivia];
    }

    /** Gasto total del periodo (Bingo + Trivia) en USD. */
    private function spentSince(string $userId, Carbon $since) : float
    {
        return array_sum($this->spentByGameSince($userId, $since));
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
