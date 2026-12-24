<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Ciclo de vida de una partida de Stop: crear, unirse, empezar, avanzar de ronda y terminar. */
final class StopGameService
{
    public function __construct(private readonly StopRoundService $rounds, private readonly StopLobbyBroadcaster $lobby)
    {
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

            return $this->rounds->startRound($game, $now);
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
        }

        return $player;
    }

    /** Un jugador (no el anfitrión) sale de la sala mientras espera. Idempotente. */
    public function leave(StopGame $game, string $userId) : void
    {
        DB::transaction(function() use ($game, $userId) : void {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if ($game->status !== StopGameStatus::WAITING->value) {
                throw StopException::gameNotJoinable();
            }

            StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $userId])->forceDelete();
        });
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
    }
}
