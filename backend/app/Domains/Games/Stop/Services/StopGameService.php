<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopGameBan;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Ciclo de vida de una partida de Stop: crear, unirse, empezar, avanzar de ronda y terminar. */
final class StopGameService
{
    public function __construct(
        private readonly StopRoundService $rounds,
        private readonly StopLobbyBroadcaster $lobby,
        private readonly StopPlayersBroadcaster $players,
    ) {
    }

    /**
     * Pasa a la siguiente ronda o, si era la última, termina la partida.
     * Devuelve la nueva ronda o null cuando la partida terminó.
     */
    public function advance(StopGame $game, ?CarbonInterface $now = null) : ?StopRound
    {
        return DB::transaction(function() use ($game, $now) : ?StopRound {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if ($game->status !== StopGameStatus::PLAYING->value) {
                throw StopException::gameNotPlaying();
            }

            $last = StopRound::query()->where('game_id', $game->id)->orderByDesc('number')->first();
            if ($last && $last->status !== StopRoundStatus::CLOSED->value) {
                throw StopException::notYetClosable();
            }

            $room = StopRoom::query()->findOrFail($game->room_id);
            if ($game->current_round >= $room->rounds_count) {
                $this->finish($game, $room, $now);

                return null;
            }

            // Todos ausentes: nadie contestó las últimas rondas. Se cancela en vez de gastar jobs hasta la última ronda.
            if ($this->everyoneIsAway($game)) {
                Log::info('[Stop] partida cancelada por inactividad de todos los jugadores', ['game_id' => (string) $game->id]);
                $this->cancelPlaying($game, $room);

                return null;
            }

            return $this->startNextRound($game, $room, $now);
        });
    }

    /** El anfitrión cancela su sala mientras espera jugadores. */
    public function cancel(StopGame $game) : void
    {
        DB::transaction(function() use ($game) : void {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if ($game->status !== StopGameStatus::WAITING->value) {
                throw StopException::gameNotJoinable();
            }

            $game->update(['status' => StopGameStatus::CANCELLED->value]);
            StopRoom::query()->whereKey($game->room_id)->update(['status' => StopGameStatus::CANCELLED->value]);
        });
    }

    public function createGame(StopRoom $room) : StopGame
    {
        return StopGame::create(['room_id' => $room->id, 'status' => StopGameStatus::WAITING->value]);
    }

    public function join(StopGame $game, string $userId) : StopPlayer
    {
        $player = DB::transaction(function() use ($game, $userId) : StopPlayer {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if ($game->status !== StopGameStatus::WAITING->value) {
                throw StopException::gameNotJoinable();
            }

            if (StopGameBan::query()->where(['game_id' => $game->id, 'user_id' => $userId])->exists()) {
                throw StopException::removedFromRoom();
            }

            $existing = StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $userId])->first();
            if ($existing) {
                return $existing;
            }

            $room = StopRoom::query()->findOrFail($game->room_id);
            if (StopPlayer::query()->where('game_id', $game->id)->count() >= $room->max_players) {
                throw StopException::roomFull();
            }

            return StopPlayer::create(['game_id' => $game->id, 'user_id' => $userId]);
        });

        // Fuera de la transacción (ya confirmada): el lobby ve el recuento real y un fallo de Reverb no revierte nada.
        if ($player->wasRecentlyCreated) {
            $this->lobby->roomUpdated($game);
            $this->players->changed($game);
        }

        return $player;
    }

    /**
     * Un jugador sale. En la sala de espera deja de ser jugador; si es el anfitrión, la sala pasa al jugador que lleva más
     * tiempo dentro (o se cierra si no queda nadie). En una partida en curso se marca como ausente: conserva su puntaje
     * en la clasificación pero ya no responde ni pulsa ¡STOP!. Idempotente.
     */
    public function leave(StopGame $game, string $userId) : void
    {
        $outcome = DB::transaction(function() use ($game, $userId) : string {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);

            if ($game->status === StopGameStatus::PLAYING->value) {
                return $this->leavePlaying($game, $userId);
            }

            if ($game->status !== StopGameStatus::WAITING->value) {
                throw StopException::gameNotJoinable();
            }

            return $this->leaveWaiting($game, $userId);
        });

        // Fuera de la transacción: un fallo de Reverb no revierte la salida.
        if ($outcome === 'closed') {
            $this->lobby->roomClosed($game);

            return;
        }

        $this->lobby->roomUpdated($game);
        $this->players->changed($game, $outcome === 'host_changed');
    }

    public function start(StopGame $game, ?CarbonInterface $now = null) : StopRound
    {
        $round = DB::transaction(function() use ($game, $now) : StopRound {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if ($game->status !== StopGameStatus::WAITING->value) {
                throw StopException::gameNotJoinable();
            }

            $min = (int) config('stop.rooms.min_players');
            if (StopPlayer::query()->where('game_id', $game->id)->count() < $min) {
                throw StopException::notEnoughPlayers($min);
            }

            $game->update(['status' => StopGameStatus::PLAYING->value, 'started_at' => $now ?? now()]);
            StopRoom::query()->whereKey($game->room_id)->update(['status' => StopGameStatus::PLAYING->value]);

            return $this->rounds->startRound($game, $now);
        });

        $this->lobby->roomClosed($game);

        return $round;
    }

    private function cancelPlaying(StopGame $game, StopRoom $room) : void
    {
        $game->update(['status' => StopGameStatus::CANCELLED->value]);
        $room->update(['status' => StopGameStatus::CANCELLED->value]);
    }

    /** Las últimas `stop.afk_rounds` rondas cerradas no tienen ni una respuesta (0 lo desactiva). */
    private function everyoneIsAway(StopGame $game) : bool
    {
        $n = (int) config('stop.afk_rounds');
        if ($n < 1 || $game->current_round < $n) {
            return false;
        }

        $recent = StopRound::query()->where('game_id', $game->id)->where('status', StopRoundStatus::CLOSED->value)
            ->orderByDesc('number')->limit($n)->pluck('id');
        if ($recent->count() < $n) {
            return false;
        }

        return ! StopAnswer::query()->whereIn('round_id', $recent)->exists();
    }

    private function finish(StopGame $game, StopRoom $room, ?CarbonInterface $now) : void
    {
        $position = 0;
        $previous = null;
        $rank = 0;
        foreach (StopPlayer::query()->where('game_id', $game->id)->orderByDesc('total_score')->get() as $player) {
            $rank++;
            // Empate de puntos = misma posición.
            $position = $player->total_score === $previous ? $position : $rank;
            $previous = $player->total_score;
            $player->update(['position' => $position]);
        }

        $game->update(['status' => StopGameStatus::FINISHED->value, 'finished_at' => $now ?? now()]);
        $room->update(['status' => StopGameStatus::FINISHED->value]);

        // Tras confirmar la transacción: un fallo al guardar estadísticas no puede deshacer ni envenenar el cierre de la partida.
        $gameId = (string) $game->id;
        DB::afterCommit(function() use ($gameId) : void {
            app(StopPlayerStatsService::class)->recordFinishedGame($gameId);
            app(StopRewardsService::class)->award($gameId);
            app(StopIntegrityService::class)->analyze($gameId);
        });
    }

    /** Salida en partida en curso: queda ausente (conserva su puntaje). */
    private function leavePlaying(StopGame $game, string $userId) : string
    {
        StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $userId])->whereNull('left_at')->update(['left_at' => now()]);

        // Práctica: si el único humano se va, los bots no juegan solos.
        $room = StopRoom::query()->findOrFail($game->room_id);
        if ($room->is_practice && (string) $room->host_id === $userId) {
            $this->cancelPlaying($game, $room);
        }

        return 'left';
    }

    /** Salida en la sala de espera: deja de ser jugador; si era el anfitrión, la sala pasa a otro o se cierra. */
    private function leaveWaiting(StopGame $game, string $userId) : string
    {
        $room = StopRoom::query()->lockForUpdate()->findOrFail($game->room_id);
        StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $userId])->forceDelete();

        if ((string) $room->host_id !== $userId) {
            return 'left';
        }

        $next = StopPlayer::query()->where('game_id', $game->id)->orderBy('id')->first();
        if (! $next) {
            $game->update(['status' => StopGameStatus::CANCELLED->value]);
            $room->update(['status' => StopGameStatus::CANCELLED->value]);

            return 'closed';
        }

        $room->update(['host_id' => $next->user_id]);

        return 'host_changed';
    }

    /** Inicia la siguiente ronda; si ya no hay categorías suficientes, termina la partida con la clasificación actual. */
    private function startNextRound(StopGame $game, StopRoom $room, ?CarbonInterface $now) : ?StopRound
    {
        try {
            return $this->rounds->startRound($game, $now);
        } catch (StopException $e) {
            if ($e->errorCode() !== 'STOP_NOT_ENOUGH_CATEGORIES') {
                throw $e;
            }

            // Se desactivaron categorías a mitad de partida: sin esto la partida quedaba atascada para siempre.
            Log::error('[Stop] sin categorías suficientes para la siguiente ronda: se termina la partida con la clasificación actual', ['game_id' => (string) $game->id]);
            $this->finish($game, $room, $now);

            return null;
        }
    }
}
