<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Events\Games\Stop\StopRematchReady;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Revancha: el anfitrión de una partida terminada crea una sala nueva con los mismos ajustes (una sola por partida) y
 * quienes jugaron la partida (y no la abandonaron) entran con un clic, aunque la sala sea privada: no hace falta
 * repartir un código nuevo. Nadie ajeno a la partida puede entrar por aquí.
 */
final class StopRematchService
{
    public function __construct(private readonly StopGameService $games, private readonly StopHostingRules $hosting)
    {
    }

    /** Crea la sala de revancha (idempotente: si ya existe y sigue esperando, devuelve esa). */
    public function create(StopGame $old, string $hostId) : StopGame
    {
        $new = DB::transaction(function() use ($old, $hostId) : StopGame {
            $old = StopGame::query()->lockForUpdate()->findOrFail($old->id);
            $room = StopRoom::query()->findOrFail($old->room_id);
            if ((string) $room->host_id !== $hostId) {
                throw StopException::notHostFor($old->hasPlayer($hostId));
            }

            if ($old->status !== StopGameStatus::FINISHED->value || $room->is_practice) {
                throw StopException::rematchNotAvailable(); // la práctica se repite desde la entrada de Stop
            }

            $existing = $old->rematch_game_id ? StopGame::query()->find($old->rematch_game_id) : null;
            if ($existing && $existing->status === StopGameStatus::WAITING->value) {
                return $existing;
            }

            if ($old->rematch_game_id) {
                throw StopException::rematchNotAvailable(); // la revancha ya empezó o se canceló: no se crea otra
            }

            // Mismos límites que al crear una sala (un jugador que heredó una sala pública no la copia como pública).
            $host = User::query()->findOrFail($hostId);
            $this->hosting->assertCanOpenRoom($host);

            $newRoom = StopRoom::create($this->hosting->constrain($host, [
                'code' => StopRoomCode::generate(),
                'title' => $room->title,
                'host_id' => $hostId,
                'locale' => $room->locale,
                'visibility' => $room->visibility,
                'max_players' => $room->max_players,
                'rounds_count' => $room->rounds_count,
                'categories_per_round' => $room->categories_per_round,
                'round_seconds' => $room->round_seconds,
                'grace_seconds' => $room->grace_seconds,
                'hard_letters' => $room->hard_letters,
                'category_ids' => $room->category_ids,
            ]));
            $new = $this->games->createGame($newRoom);
            $old->update(['rematch_game_id' => $new->id]);

            return $new;
        });

        // Fuera de la transacción: el anfitrión entra (anuncia en el lobby si es pública) y se avisa a los jugadores.
        $this->games->join($new, $hostId);
        $this->announce($old, $new);

        return $new;
    }

    /** Un jugador de la partida terminada entra a la revancha. Idempotente. */
    public function join(StopGame $old, string $userId) : StopGame
    {
        $new = $old->rematch_game_id ? StopGame::query()->find($old->rematch_game_id) : null;
        $played = StopPlayer::query()->where(['game_id' => $old->id, 'user_id' => $userId])->first(['id', 'left_at']);
        if (! $new || ! $played || $played->left_at !== null) {
            throw StopException::rematchNotAvailable();
        }

        $this->games->join($new, $userId);

        return $new;
    }

    private function announce(StopGame $old, StopGame $new) : void
    {
        try {
            broadcast(new StopRematchReady((string) $old->id, ['rematch_game_id' => (string) $new->id]));
        } catch (Throwable $e) {
            Log::warning('[Stop] no se pudo avisar de la revancha: ' . $e->getMessage(), ['game_id' => (string) $old->id]);
        }
    }
}
