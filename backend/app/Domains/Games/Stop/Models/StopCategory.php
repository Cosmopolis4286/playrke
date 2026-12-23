<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopCategory extends BaseModel
{
    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected $table = 'stop_categories';
}
