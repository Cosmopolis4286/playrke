<?php

namespace App\Domains\Games\Bingo\Models\Card;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/**
 * Compra de cartones rechazada (saldo, precio cambiado, duplicada, sala
 * cerrada…). Solo para métricas de venta perdida; nunca bloquea la compra.
 */
final class BingoPurchaseAttempt extends Model
{
    use SnowflakeId;

    protected $casts = [
        'card_count' => 'integer',
        'custom_count' => 'integer',
        'special_count' => 'integer',
        'required_amount' => 'decimal:4',
        'wallet_balance' => 'decimal:4',
    ];

    protected $fillable = [
        'user_id', 'room_id', 'error_code', 'card_count', 'custom_count', 'special_count',
        'required_amount', 'wallet_balance',
    ];

    protected $table = 'bingo_purchase_attempts';
}
