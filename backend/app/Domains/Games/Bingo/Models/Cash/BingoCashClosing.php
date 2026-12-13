<?php

namespace App\Domains\Games\Bingo\Models\Cash;

use App\Models\Currency;
use App\Models\User;
use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cierre de caja diario de un vendedor (ver CashClosingService). */
final class BingoCashClosing extends Model
{
    use SnowflakeId;

    protected $table = 'bingo_cash_closings';

    protected $fillable = [
        'seller_user_id', 'currency_id', 'closing_date', 'payments_count',
        'expected_amount', 'counted_amount', 'difference', 'notes',
        'closed_by_user_id', 'closed_by_role',
    ];

    protected $casts = [
        'closing_date' => 'date:Y-m-d',
        'expected_amount' => 'decimal:2',
        'counted_amount' => 'decimal:2',
        'difference' => 'decimal:2',
    ];

    public function currency() : BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function seller() : BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }
}
