<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopPlayer extends BaseModel
{
    /** Alto volumen y su tabla ya es el historial: no se audita cada guardado (ver Auditable). */
    protected bool $auditEnabled = false;
    protected $casts = [
        'total_score' => 'integer',
        'position' => 'integer',
        'left_at' => 'datetime',
    ];

    protected $table = 'stop_players';
}
