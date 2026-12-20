<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Remittance;

use App\Domains\Games\Bingo\Models\Remittance\BingoAgencyRemittance;
use App\Models\Roles\CommerceReceivingAccount;
use App\Models\Roles\Subsidiary;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Libro de remesas agencia → comercializadora.
 *
 * Cuando una agencia valida un pago de un jugador externo (reviewed_by_role =
 * 'subsidiary'), el dinero queda en su red. De cada venta, el vendedor y la
 * agencia retienen su comisión y el resto lo debe remitir a la cuenta de su
 * comercializadora:
 *
 *   adeudado = Σ (sale_amount − comisión del vendedor − comisión de la agencia)
 *              de los lotes ACTIVE cuyo pago aprobó la agencia
 *
 * Las remesas CONFIRMED y las PENDING (declaradas, aún sin revisar) descuentan
 * del adeudado; las DISPUTED no. La comercializadora confirma o disputa.
 */
final class AgencyRemittanceService
{
    /**
     * Saldo por moneda de una agencia.
     *
     * @return Collection<string, array{currency_id: string, owed: float, confirmed: float, pending: float, balance: float}>
     */
    public function balances(Subsidiary $agency) : Collection
    {
        $owed = DB::table('bingo_card_payments as p')
            ->join('bingo_card_lots as l', 'l.id', '=', 'p.card_lot_id')
            ->where('p.payment_status', 'APPROVED')
            ->where('p.reviewed_by_role', 'subsidiary')
            ->where('p.reviewed_by_user_id', $agency->user_id)
            ->whereNull('p.deleted_at')
            ->where('l.status', 'ACTIVE')
            ->groupBy('l.currency_id')
            ->selectRaw('l.currency_id, SUM(l.sale_amount - COALESCE(l.commission_amount, 0) - COALESCE(l.subsidiary_commission_amount, 0)) as owed')
            ->pluck('owed', 'currency_id');

        $remitted = BingoAgencyRemittance::query()
            ->where('subsidiary_id', $agency->id)
            ->whereIn('status', [BingoAgencyRemittance::STATUS_PENDING, BingoAgencyRemittance::STATUS_CONFIRMED])
            ->groupBy('currency_id', 'status')
            ->selectRaw('currency_id, status, SUM(amount) as total')
            ->get()
            ->groupBy('currency_id');

        return $owed->keys()->merge($remitted->keys())->unique()->mapWithKeys(function($currencyId) use ($owed, $remitted) {
            $currencyId = (string) $currencyId;
            $rows = $remitted->get($currencyId, collect());
            $confirmed = (float) $rows->firstWhere('status', BingoAgencyRemittance::STATUS_CONFIRMED)?->total;
            $pending = (float) $rows->firstWhere('status', BingoAgencyRemittance::STATUS_PENDING)?->total;
            $owedAmount = round((float) ($owed[$currencyId] ?? 0), 2);

            return [$currencyId => [
                'currency_id' => $currencyId,
                'owed' => $owedAmount,
                'confirmed' => round($confirmed, 2),
                'pending' => round($pending, 2),
                'balance' => round($owedAmount - $confirmed - $pending, 2),
            ]];
        });
    }

    /**
     * La comercializadora confirma que el dinero llegó a su cuenta.
     */
    public function confirm(BingoAgencyRemittance $remittance, int|string $userId, ?string $notes = null) : BingoAgencyRemittance
    {
        return $this->resolve($remittance, BingoAgencyRemittance::STATUS_CONFIRMED, $userId, $notes);
    }

    /**
     * La agencia declara una remesa a la cuenta de su comercializadora.
     *
     * @param array{currency_id: string, amount: float|int|string, reference: string, receiving_account_id?: ?string, notes?: ?string} $data
     *
     * @throws DomainException
     */
    public function declare(Subsidiary $agency, array $data, int|string $userId, ?UploadedFile $proof = null) : BingoAgencyRemittance
    {
        if (! $agency->commerce_id) {
            throw new DomainException('La agencia no tiene comercializadora asignada.');
        }

        $amount = round((float) $data['amount'], 2);
        if ($amount <= 0) {
            throw new DomainException('El monto de la remesa debe ser mayor que cero.');
        }

        $account = null;
        if (! empty($data['receiving_account_id'])) {
            $account = CommerceReceivingAccount::query()
                ->whereKey($data['receiving_account_id'])
                ->where('commerce_id', $agency->commerce_id)
                ->where('currency_id', $data['currency_id'])
                ->where('status', 'ACTIVE')
                ->first();

            if (! $account) {
                throw new DomainException('La cuenta elegida no pertenece a tu comercializadora o no está activa para esa moneda.');
            }
        }

        $path = $proof ? $proof->storeAs(
            BingoAgencyRemittance::DIRECTORY . '/' . date('Y/m'),
            Str::uuid() . '.' . ($proof->extension() ?: 'jpg'),
            BingoAgencyRemittance::DISK,
        ) : null;

        try {
            return DB::transaction(function() use ($agency, $data, $amount, $account, $path, $userId) {
                // Serializa las remesas de la agencia: dos declaraciones simultáneas
                // no pueden sumar más que el saldo.
                Subsidiary::whereKey($agency->id)->lockForUpdate()->first();

                $balance = (float) ($this->balances($agency)->get((string) $data['currency_id'])['balance'] ?? 0);
                if ($amount > $balance + 0.004) {
                    throw new DomainException('El monto supera lo que adeudas a tu comercializadora en esa moneda (' . number_format(max(0, $balance), 2, '.', '') . ').');
                }

                return BingoAgencyRemittance::create([
                    'subsidiary_id' => (string) $agency->id,
                    'commerce_id' => (string) $agency->commerce_id,
                    'currency_id' => (string) $data['currency_id'],
                    'receiving_account_id' => $account?->id,
                    'amount' => $amount,
                    'reference' => trim((string) $data['reference']),
                    'proof_path' => $path,
                    'notes' => $data['notes'] ?? null,
                    'status' => BingoAgencyRemittance::STATUS_PENDING,
                    'created_by_user_id' => $userId,
                ]);
            });
        } catch (Throwable $e) {
            // La remesa no se registró: no dejar el comprobante huérfano en disco.
            if ($path) {
                Storage::disk(BingoAgencyRemittance::DISK)->delete($path);
            }

            throw $e;
        }
    }

    /**
     * La comercializadora disputa la remesa (no llegó o el monto no coincide):
     * deja de descontar del adeudado y la agencia puede volver a declararla.
     */
    public function dispute(BingoAgencyRemittance $remittance, int|string $userId, ?string $notes = null) : BingoAgencyRemittance
    {
        return $this->resolve($remittance, BingoAgencyRemittance::STATUS_DISPUTED, $userId, $notes);
    }

    private function resolve(BingoAgencyRemittance $remittance, string $status, int|string $userId, ?string $notes) : BingoAgencyRemittance
    {
        return DB::transaction(function() use ($remittance, $status, $userId, $notes) {
            $locked = BingoAgencyRemittance::whereKey($remittance->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== BingoAgencyRemittance::STATUS_PENDING) {
                throw new DomainException('Solo se pueden resolver remesas en estado PENDING.');
            }

            $locked->update([
                'status' => $status,
                'resolved_by_user_id' => $userId,
                'resolved_at' => now(),
                'resolution_notes' => $notes,
            ]);

            return $locked->fresh();
        });
    }
}
