<?php

namespace App\Domains\Games\Bingo\Models\Room;

use App\Traits\SnowflakeId;
use Illuminate\Database\Eloquent\Model;

/**
 * Visita de un jugador al lobby de una sala (embudo). Solo métrica.
 */
final class BingoRoomVisit extends Model
{
    use SnowflakeId;

    /** Orígenes aceptados; cualquier otro valor cae en 'direct'. */
    public const SOURCES = ['lobby', 'code', 'invitation', 'notification', 'direct'];

    protected $casts = [
        'visits_count' => 'integer',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    protected $fillable = ['room_id', 'user_id', 'source', 'visits_count', 'first_seen_at', 'last_seen_at'];

    protected $table = 'bingo_room_visits';

    public static function normalizeSource(?string $source) : string
    {
        return in_array($source, self::SOURCES, true) ? $source : 'direct';
    }
}
