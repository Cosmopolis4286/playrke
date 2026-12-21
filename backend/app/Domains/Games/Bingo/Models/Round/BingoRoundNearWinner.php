<?php

namespace App\Domains\Games\Bingo\Models\Round;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/**
 * Jugador a 1 ficha de ganar cuando se declaró el ganador de la ronda. Solo métrica.
 */
final class BingoRoundNearWinner extends Model
{
    use SnowflakeId;

    protected $casts = [
        'cards_count' => 'integer',
        'balls_drawn' => 'integer',
        'winners_count' => 'integer',
    ];

    protected $fillable = ['room_id', 'round_id', 'user_id', 'cards_count', 'balls_drawn', 'winners_count'];

    protected $table = 'bingo_round_near_winners';
}
