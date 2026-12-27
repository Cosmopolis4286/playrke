<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use Illuminate\Database\Eloquent\Model;

/** Indicio de posible trampa en una partida terminada; solo para revisión humana. */
class StopIntegritySignal extends Model
{
    public const UPDATED_AT = null;

    protected $casts = ['count' => 'integer', 'detail' => 'array', 'created_at' => 'datetime'];

    protected $guarded = [];

    protected $table = 'stop_integrity_signals';
}
