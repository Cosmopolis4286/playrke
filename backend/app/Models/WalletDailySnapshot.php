<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/** Foto diaria de lo que la plataforma debe a los jugadores, por moneda. */
final class WalletDailySnapshot extends Model
{
    use SnowflakeId;

    protected $casts = [
        'snapshot_date' => 'date:Y-m-d',
        'total_balance' => 'float', 'total_bonus' => 'float',
        'total_pending_debt' => 'float', 'total_held' => 'float',
    ];

    protected $fillable = [
        'snapshot_date', 'currency_id', 'wallets_count', 'wallets_with_balance',
        'total_balance', 'total_bonus', 'total_pending_debt', 'total_held',
    ];

    protected $table = 'wallet_daily_snapshots';
}
