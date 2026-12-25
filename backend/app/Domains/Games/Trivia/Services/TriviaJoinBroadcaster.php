<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Events\Games\Trivia\TriviaPlayerJoined;
use App\Events\Games\Trivia\TriviaPlayersJoined;
use App\Jobs\Games\Trivia\PublishTriviaRoomJoins;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa de las entradas a la sala de espera sin que cada una sea un mensaje a todos los inscritos (con 1000 jugadores,
 * 1000 entradas eran 1000 × 1000 envíos). El primer aviso de la ventana (`trivia.room.join_coalesce_seconds`) sale al
 * instante y las entradas siguientes se juntan en un único aviso final. Con 0 cada entrada se avisa por separado.
 */
final class TriviaJoinBroadcaster
{
    public function announce(string $roomId, string $playerId, string $playerName, int $currentPlayerCount, ?string $teamId = null) : void
    {
        $window = $this->window();

        if ($window <= 0 || Cache::add($this->sentKey($roomId), 1, $window)) {
            $this->send(new TriviaPlayerJoined($roomId, $playerId, $playerName, $currentPlayerCount, $teamId));

            return;
        }

        $this->remember($roomId, ['id' => $playerId, 'name' => $playerName, 'teamId' => $teamId, 'count' => $currentPlayerCount]);

        if (Cache::add($this->trailingKey($roomId), 1, $window + 1)) {
            PublishTriviaRoomJoins::dispatch($roomId)->delay(now()->addSeconds($window));
        }
    }

    /** Aviso final de la ráfaga (lo despacha el job): publica a todos los que entraron mientras tanto. */
    public function publishPending(string $roomId) : void
    {
        $batch = Cache::lock($this->lockKey($roomId), 5)->block(2, function() use ($roomId) {
            $batch = Cache::get($this->batchKey($roomId), []);
            Cache::forget($this->batchKey($roomId));

            return $batch;
        });
        Cache::forget($this->trailingKey($roomId));

        $window = $this->window();
        if ($window > 0) {
            Cache::put($this->sentKey($roomId), 1, $window);
        }

        if (! is_array($batch) || $batch === []) {
            return;
        }

        $players = array_map(fn (array $p) => ['id' => $p['id'], 'name' => $p['name'], 'teamId' => $p['teamId']], array_slice($batch, 0, TriviaPlayersJoined::MAX_PLAYERS));
        $this->send(new TriviaPlayersJoined($roomId, $players, max(0, count($batch) - count($players)), (int) end($batch)['count']));
    }

    private function batchKey(string $roomId) : string
    {
        return "trivia:room:{$roomId}:join-batch";
    }

    private function lockKey(string $roomId) : string
    {
        return "trivia:room:{$roomId}:join-batch-lock";
    }

    private function remember(string $roomId, array $entry) : void
    {
        try {
            Cache::lock($this->lockKey($roomId), 5)->block(2, function() use ($roomId, $entry) : void {
                $batch = Cache::get($this->batchKey($roomId), []);
                $batch[] = $entry;
                Cache::put($this->batchKey($roomId), $batch, $this->window() + 30);
            });
        } catch (Throwable $e) {
            Log::warning('[Trivia] no se pudo juntar la entrada a la sala: ' . $e->getMessage(), ['room_id' => $roomId]);
        }
    }

    /** Un fallo del tiempo real nunca debe romper la inscripción: la sala de espera se resincroniza por HTTP. */
    private function send(object $event) : void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            Log::warning('[Trivia] broadcast de entradas falló: ' . $e->getMessage());
        }
    }

    private function sentKey(string $roomId) : string
    {
        return "trivia:room:{$roomId}:join-sent";
    }

    private function trailingKey(string $roomId) : string
    {
        return "trivia:room:{$roomId}:join-trailing";
    }

    private function window() : int
    {
        return max(0, (int) config('trivia.room.join_coalesce_seconds', 1));
    }
}
