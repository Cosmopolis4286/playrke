<?php

namespace App\Models;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/** Gasto de marketing por canal/campaña y día (para costo por registro y por depositante). */
final class AcquisitionCost extends Model
{
    use SnowflakeId;

    protected $casts = ['spent_on' => 'date:Y-m-d', 'amount_usd' => 'float'];

    protected $fillable = ['source', 'campaign', 'spent_on', 'amount_usd', 'note', 'created_by'];

    protected $table = 'acquisition_costs';
}
