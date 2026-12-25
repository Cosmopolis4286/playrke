<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopRound extends BaseModel
{
    /** Alto volumen y su tabla ya es el historial: no se audita cada guardado (ver Auditable). */
    protected bool $auditEnabled = false;
    protected $casts = [
        'number' => 'integer',
        'category_ids' => 'array',
        'started_at' => 'datetime',
        'ends_at' => 'datetime',
        'stopped_at' => 'datetime',
        'grace_ends_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected $table = 'stop_rounds';
}
