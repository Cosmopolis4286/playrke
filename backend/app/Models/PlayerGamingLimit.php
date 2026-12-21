<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/**
 * Límites de gasto autoimpuestos y autoexclusión del jugador (juego responsable).
 */
final class PlayerGamingLimit extends Model
{
    use SnowflakeId;

    /** Periodos de límite y su columna. */
    public const PERIODS = [
        'daily' => 'daily_limit_usd',
        'weekly' => 'weekly_limit_usd',
        'monthly' => 'monthly_limit_usd',
    ];

    protected $casts = [
        'daily_limit_usd' => 'decimal:2',
        'weekly_limit_usd' => 'decimal:2',
        'monthly_limit_usd' => 'decimal:2',
        'pending_limits' => 'array',
        'pending_effective_at' => 'datetime',
        'self_excluded_until' => 'datetime',
        'self_excluded_at' => 'datetime',
    ];

    protected $fillable = [
        'user_id', 'daily_limit_usd', 'weekly_limit_usd', 'monthly_limit_usd',
        'pending_limits', 'pending_effective_at', 'self_excluded_until', 'self_excluded_at',
    ];

    protected $table = 'player_gaming_limits';
}
