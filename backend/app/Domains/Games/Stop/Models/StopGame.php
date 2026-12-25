<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Models\BaseModel;

class StopGame extends BaseModel
{
    protected $casts = [
        'current_round' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    protected $table = 'stop_games';

    public function hasPlayer(string $userId) : bool
    {
        return StopPlayer::query()->where(['game_id' => $this->id, 'user_id' => $userId])->exists();
    }

    /** Id de la revancha mientras siga esperando jugadores; null si no hay, ya empezó o se canceló. */
    public function openRematchId() : ?string
    {
        if (! $this->rematch_game_id) {
            return null;
        }

        $status = static::query()->whereKey($this->rematch_game_id)->value('status');

        return $status === StopGameStatus::WAITING->value ? (string) $this->rematch_game_id : null;
    }
}
