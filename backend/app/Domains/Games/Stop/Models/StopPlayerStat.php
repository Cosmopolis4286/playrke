<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Models;

use Illuminate\Database\Eloquent\Model;

/** Estadísticas acumuladas de un jugador. Clave primaria = user_id; sin borrado lógico ni auditoría (se escribe en cada partida). */
class StopPlayerStat extends Model
{
    public $incrementing = false;

    protected $casts = [
        'games_played' => 'integer',
        'games_won' => 'integer',
        'total_points' => 'integer',
        'best_game_score' => 'integer',
        'answers_total' => 'integer',
        'answers_valid' => 'integer',
        'stops_pressed' => 'integer',
        'last_played_at' => 'datetime',
    ];

    protected $guarded = [];

    protected $keyType = 'string';

    protected $primaryKey = 'user_id';

    protected $table = 'stop_player_stats';
}
