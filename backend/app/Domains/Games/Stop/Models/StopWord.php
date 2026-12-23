<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopWord extends BaseModel
{
    protected $casts = [
        'approvals_count' => 'integer',
        'rejections_count' => 'integer',
    ];

    protected $table = 'stop_words';
}
