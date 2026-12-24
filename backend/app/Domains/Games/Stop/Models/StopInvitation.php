<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Models\BaseModel;

class StopInvitation extends BaseModel
{
    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const EXPIRED = 'expired';

    public const PENDING = 'pending';

    protected $casts = ['responded_at' => 'datetime'];

    protected $table = 'stop_invitations';
}
