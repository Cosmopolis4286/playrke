<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Cash;

use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Cash\BingoCashClosing;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cierre de caja diario. Por vendedor y moneda, para una fecha (zona horaria de
 * la app), resume las ventas del día:
 *  - efectivo APPROVED = lo que el vendedor debe entregar (esperado);
 *  - otros métodos aprobados (transferencia, pago móvil…) = informativo, ya
 *    llegaron por banco;
 *  - PENDING = ventas sin revisar. Mientras existan en efectivo, el día no cierra.
 */
final class CashClosingService
{
    public const CASH_METHOD = 'cash';

    /**
     * @throws DomainException
     */
    public function close(
        CarbonImmutable $date,
        string $sellerUserId,
        string $currencyId,
        float $counted,
        int|string $closedByUserId,
        string $closedByRole,
        ?string $notes = null,
    ) : BingoCashClosing {
        if ($date->isFuture()) {
            throw new DomainException('No se puede cerrar la caja de una fecha futura.');
        }

        if ($counted < 0) {
            throw new DomainException('El monto contado no puede ser negativo.');
        }

        return DB::transaction(function() use ($date, $sellerUserId, $currencyId, $counted, $closedByUserId, $closedByRole, $notes) {
            // Serializa cierres concurrentes del mismo vendedor/día.
            DB::table('users')->where('id', $sellerUserId)->lockForUpdate()->value('id');

            $base = BingoCardPayment::query()
                ->where('seller_user_id', $sellerUserId)
                ->where('currency_id', $currencyId)
                ->whereNotNull('external_player_id')
                ->where('payment_method', self::CASH_METHOD)
                ->whereBetween('created_at', [$date->startOfDay(), $date->endOfDay()]);

            if ((clone $base)->where('payment_status', 'PENDING')->exists()) {
                throw new DomainException('Hay ventas en efectivo sin revisar ese día: apruébalas o recházalas antes de cerrar la caja.');
            }

            $approved = (clone $base)->where('payment_status', 'APPROVED');
            $expected = round((float) $approved->sum('payment_amount'), 2);
            $count = (int) $approved->count();

            try {
                return BingoCashClosing::create([
                    'seller_user_id' => $sellerUserId,
                    'currency_id' => $currencyId,
                    'closing_date' => $date->toDateString(),
                    'payments_count' => $count,
                    'expected_amount' => $expected,
                    'counted_amount' => round($counted, 2),
                    'difference' => round($counted - $expected, 2),
                    'notes' => $notes,
                    'closed_by_user_id' => $closedByUserId,
                    'closed_by_role' => $closedByRole,
                ]);
            } catch (QueryException $e) {
                throw new DomainException('La caja de este vendedor ya fue cerrada para esa fecha.', previous: $e);
            }
        });
    }

    /**
     * @param string[]|null $sellerUserIds null = todos (admin)
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function summary(CarbonImmutable $date, ?array $sellerUserIds) : Collection
    {
        $rows = BingoCardPayment::query()
            ->whereBetween('created_at', [$date->startOfDay(), $date->endOfDay()])
            ->when($sellerUserIds !== null, fn ($q) => $q->whereIn('seller_user_id', $sellerUserIds))
            ->whereNotNull('external_player_id')
            ->groupBy('seller_user_id', 'currency_id', 'payment_status', 'payment_method')
            ->selectRaw('seller_user_id, currency_id, payment_status, payment_method, COUNT(*) as n, SUM(payment_amount) as total')
            ->get();

        $closings = BingoCashClosing::query()
            ->whereOnDay('closing_date', $date->toDateString())
            ->get()
            ->keyBy(fn ($c) => $c->seller_user_id . '|' . $c->currency_id);

        return $rows->groupBy(fn ($r) => $r->seller_user_id . '|' . $r->currency_id)->map(function($group, $key) use ($closings) {
            $isCash = fn ($r) => $r->payment_method === self::CASH_METHOD;
            $sum = fn (callable $filter) => round((float) $group->filter($filter)->sum('total'), 2);
            $count = fn (callable $filter) => (int) $group->filter($filter)->sum('n');
            $closing = $closings->get($key);

            return [
                'seller_user_id' => (string) $group->first()->seller_user_id,
                'currency_id' => (string) $group->first()->currency_id,
                'cash_expected' => $sum(fn ($r) => $isCash($r) && $r->payment_status === 'APPROVED'),
                'cash_count' => $count(fn ($r) => $isCash($r) && $r->payment_status === 'APPROVED'),
                'cash_pending' => $count(fn ($r) => $isCash($r) && $r->payment_status === 'PENDING'),
                'other_approved' => $sum(fn ($r) => ! $isCash($r) && $r->payment_status === 'APPROVED'),
                'rejected' => $count(fn ($r) => $r->payment_status === 'REJECTED'),
                'closing' => $closing ? [
                    'id' => (string) $closing->id,
                    'counted' => (float) $closing->counted_amount,
                    'expected' => (float) $closing->expected_amount,
                    'difference' => (float) $closing->difference,
                    'notes' => $closing->notes,
                ] : null,
            ];
        })->values();
    }
}
