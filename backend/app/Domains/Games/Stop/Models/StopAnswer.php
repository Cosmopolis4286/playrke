<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopAnswer extends BaseModel
{
    /** Alto volumen y su tabla ya es el historial: no se audita cada guardado (ver Auditable). */
    protected bool $auditEnabled = false;
    protected $casts = [
        'points' => 'integer',
    ];

    protected $table = 'stop_answers';
}
