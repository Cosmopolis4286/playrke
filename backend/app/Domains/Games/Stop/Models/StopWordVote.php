<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopWordVote extends BaseModel
{
    /** Alto volumen y su tabla ya es el historial: no se audita cada guardado (ver Auditable). */
    protected bool $auditEnabled = false;

    protected $table = 'stop_word_votes';
}
