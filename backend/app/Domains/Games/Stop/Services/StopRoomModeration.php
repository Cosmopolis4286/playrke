<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopGameBan;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Events\Games\Stop\StopGameFinished;
use App\Events\Games\Stop\StopPlayerRemoved;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moderar una sala: expulsar a un jugador y cerrar una sala. El anfitrión puede expulsar mientras la sala espera; un admin
 * puede expulsar en cualquier momento y cerrar cualquier sala en espera o en juego. Un expulsado no vuelve a entrar a esa
 * sala (por código ni por invitación); en otra sala puede jugar normalmente. Todo queda en el registro con quién lo hizo.
 */
final class StopRoomModeration
{
    public function __construct(
        private readonly StopLobbyBroadcaster $lobby,
        private readonly StopPlayersBroadcaster $players,
    ) {
    }

    /** Un admin cierra una sala en espera o en juego: queda cancelada y todos los jugadores lo ven. */
    public function close(StopGame $game, string $adminId) : void
    {
        DB::transaction(function() use ($game) : void {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if (! in_array($game->status, [StopGameStatus::WAITING->value, StopGameStatus::PLAYING->value], true)) {
                throw StopException::roomAlreadyClosed();
            }

            $game->update(['status' => StopGameStatus::CANCELLED->value]);
            StopRoom::query()->whereKey($game->room_id)->update(['status' => StopGameStatus::CANCELLED->value]);
        });

        Log::notice('[Stop] sala cerrada por un admin', ['game_id' => (string) $game->id, 'by' => $adminId]);

        $this->announce(new StopGameFinished((string) $game->id, ['status' => StopGameStatus::CANCELLED->value]));
        $this->lobby->roomClosed($game);
    }

    /** Expulsa a `$targetId`. El anfitrión solo con la sala en espera; el personal también durante la partida. */
    public function remove(StopGame $game, string $actorId, string $targetId, bool $asStaff) : void
    {
        $outcome = DB::transaction(function() use ($game, $actorId, $targetId, $asStaff) : string {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            $room = StopRoom::query()->findOrFail($game->room_id);

            if (! $asStaff && (string) $room->host_id !== $actorId) {
                throw StopException::notHostFor($game->hasPlayer($actorId));
            }
            if ((string) $room->host_id === $targetId) {
                throw StopException::cannotRemoveHost();
            }
            if (! in_array($game->status, [StopGameStatus::WAITING->value, StopGameStatus::PLAYING->value], true)) {
                throw StopException::roomAlreadyClosed();
            }
            if ($game->status === StopGameStatus::PLAYING->value && ! $asStaff) {
                throw StopException::kickNotAvailable();
            }

            $player = StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $targetId])->first();
            if (! $player) {
                throw StopException::notInGame();
            }

            StopGameBan::query()->firstOrCreate(['game_id' => $game->id, 'user_id' => $targetId], ['by_user_id' => $actorId]);

            if ($game->status === StopGameStatus::WAITING->value) {
                $player->forceDelete();

                return 'waiting';
            }

            // En juego conserva sus puntos y su lugar (como si hubiera abandonado), pero ya no responde.
            $player->update(['left_at' => $player->left_at ?? now()]);

            return 'playing';
        });

        Log::notice('[Stop] jugador expulsado de una sala', ['game_id' => (string) $game->id, 'target' => $targetId, 'by' => $actorId, 'staff' => $asStaff, 'phase' => $outcome]);

        $this->announce(new StopPlayerRemoved((string) $game->id, ['user_id' => $targetId]));
        $this->lobby->roomUpdated($game);
        $this->players->changed($game);
    }

    /** Un fallo del tiempo real nunca deshace la moderación: los clientes se resincronizan igualmente. */
    private function announce(object $event) : void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            Log::warning('[Stop] no se pudo avisar de la moderación: ' . $e->getMessage());
        }
    }
}
