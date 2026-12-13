<?php

namespace App\Models\Platform;

use App\Models\Currency;
use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Alerta de conciliación financiera: un movimiento de dinero que el sistema
 * no pudo completar solo y requiere acción manual. Ver FinancialReconciliationService.
 */
class FinancialReconciliationItem extends Model
{
    use SnowflakeId;

    public const STATUS_OPEN = 'OPEN';
    public const STATUS_RESOLVED = 'RESOLVED';
    /** Ronda de Bingo cerrada sin ganador con bote en dinero: decidir a mano su destino. */
    public const TYPE_BINGO_ROUND_NO_WINNER = 'BINGO_ROUND_NO_WINNER';
    /** Pago de cartón PENDING desde hace demasiado: nadie lo ha revisado. */
    public const TYPE_BINGO_PAYMENT_STALE = 'BINGO_PAYMENT_STALE';
    /** Lote cuya comisión de red no cuadra con su venta. */
    public const TYPE_BINGO_COMMISSION_MISMATCH = 'BINGO_COMMISSION_MISMATCH';
    /** Pago de cartón pendiente tras iniciar el sorteo y sin comercializadora que lo revise. */
    public const TYPE_BINGO_PAYMENT_NO_REVIEWER = 'BINGO_PAYMENT_NO_REVIEWER';
    /** Premio de Bingo con todos los reintentos de acreditación agotados: requiere revisión manual. */
    public const TYPE_BINGO_PRIZE_PAYOUT_EXHAUSTED = 'BINGO_PRIZE_PAYOUT_EXHAUSTED';
    /** No se pudo acreditar al creador su comisión al cerrar la sala. */
    public const TYPE_CREATOR_PAYOUT_FAILED = 'CREATOR_PAYOUT_FAILED';

    /** Venta offline de jugador externo revertida contablemente; el vendedor debe confirmar la entrega del dinero al comprador. */
    public const TYPE_EXTERNAL_PLAYER_REFUND_PENDING = 'EXTERNAL_PLAYER_REFUND_PENDING';
    /** El pozo del jackpot no alcanzaba para devolver el aporte de una venta reembolsada. */
    public const TYPE_JACKPOT_REVERSAL_SHORTFALL = 'JACKPOT_REVERSAL_SHORTFALL';
    /** Lote reembolsado vendido antes del desglose financiero: no se pudo revertir su venta. */
    public const TYPE_LEGACY_LOT_NOT_REVERSED = 'LEGACY_LOT_NOT_REVERSED';

    /** La wallet de plataforma no tenía saldo para devolver el RKE de una venta reembolsada. */
    public const TYPE_RKE_REVERSAL_FAILED = 'RKE_REVERSAL_FAILED';
    /** USDT recibido en la dirección de depósitos sin dueño por más de 24 h. */
    public const TYPE_USDT_UNMATCHED_TRANSFER = 'USDT_UNMATCHED_TRANSFER';

    protected $casts = [
        'id' => 'string',
        'currency_id' => 'string',
        'room_id' => 'string',
        'lot_id' => 'string',
        'resolved_by' => 'string',
        'amount' => 'decimal:4',
        'details' => 'array',
        'resolved_at' => 'datetime',
    ];

    protected $fillable = [
        'type', 'status', 'currency_id', 'amount', 'room_id', 'lot_id', 'idempotency_key',
        'message', 'details', 'resolved_at', 'resolved_by', 'resolution_notes',
    ];

    public function currency() : BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }
}
