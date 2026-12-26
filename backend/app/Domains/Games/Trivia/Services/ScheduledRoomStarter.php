<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use Illuminate\Support\Facades\DB;

/**
 * Arranque de una sala programada que ya llegó a su hora. Lo usan el job exacto (StartScheduledTriviaRoom) y el cron de
 * respaldo (trivia:start-scheduled-rooms): ambos dan el mismo resultado y, si coinciden, StartGameAction no la inicia dos veces.
 */
class ScheduledRoomStarter
{
    public const EMPTY = 'empty';

    public const STARTED = 'started';

    public const WAITING_MINIMUM = 'waiting_minimum';

    public function __construct(private readonly StartGameAction $startGame, private readonly TriviaRoomRules $rules)
    {
    }

    /**
     * @return array{result: string, game_id: ?string, players: int, eligible: int, minimum: int}
     */
    public function start(TriviaRoom $room) : array
    {
        $roomId = (string) $room->id;

        // Jugadores inscritos desde la BD (fuente de verdad): Redis pudo haber expirado.
        $playerIds = DB::connection('pgsql_trivia')
            ->table('trivia_participants')
            ->where('room_id', $roomId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['confirmed', 'registered'])
            ->pluck('user_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        if ($playerIds === []) {
            return ['result' => self::EMPTY, 'game_id' => null, 'players' => 0, 'eligible' => 0, 'minimum' => 0];
        }

        // Por debajo del mínimo la sala sigue esperando: si llegan más jugadores arranca sola; si no,
        // trivia:cancel-stale-rooms la cancela y reembolsa a los inscritos a los 30 min.
        $minimum = $this->rules->minPlayers($room);
        $eligible = count(array_diff($playerIds, [(string) $room->host_id]));
        if ($eligible < $minimum) {
            return ['result' => self::WAITING_MINIMUM, 'game_id' => null, 'players' => count($playerIds), 'eligible' => $eligible, 'minimum' => $minimum];
        }

        $state = $this->startGame->execute(roomId: $roomId, hostId: (string) $room->host_id, playerIds: $playerIds);

        return ['result' => self::STARTED, 'game_id' => (string) $state->gameId, 'players' => count($playerIds), 'eligible' => $eligible, 'minimum' => $minimum];
    }
}
