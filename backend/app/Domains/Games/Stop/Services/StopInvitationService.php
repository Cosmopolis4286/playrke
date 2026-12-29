<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopGameBan;
use App\Domains\Games\Stop\Models\StopInvitation;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Invitaciones directas a una sala en espera, públicas o privadas. Solo las ve y las acepta el invitado:
 * la sala privada sigue sin aparecer en el lobby ni por id para nadie más. Quien rechaza no puede ser reinvitado.
 */
final class StopInvitationService
{
    public function __construct(
        private readonly StopGameService $games,
        private readonly NotificationService $notifications,
        private readonly StopHostingRules $hosting,
    ) {
    }

    /** Acepta: entra a la sala (aunque sea privada) y la invitación queda cerrada. Si la sala está llena, sigue pendiente. */
    public function accept(string $invitationId, string $userId) : StopGame
    {
        $invitation = $this->pendingOf($invitationId, $userId);
        $game = StopGame::query()->find($invitation->game_id);

        if (! $game || $game->status !== StopGameStatus::WAITING->value) {
            $invitation->update(['status' => StopInvitation::EXPIRED, 'responded_at' => now()]);

            throw StopException::invitationNotFound();
        }

        $this->games->join($game, $userId);
        $invitation->update(['status' => StopInvitation::ACCEPTED, 'responded_at' => now()]);

        return $game;
    }

    /** Rechaza. Idempotente: una invitación ya cerrada no da error. */
    public function decline(string $invitationId, string $userId) : void
    {
        $invitation = StopInvitation::query()->whereKey($invitationId)->where('invitee_id', $userId)->first();
        if (! $invitation) {
            throw StopException::invitationNotFound();
        }

        if ($invitation->status === StopInvitation::PENDING) {
            $invitation->update(['status' => StopInvitation::DECLINED, 'responded_at' => now()]);
            $this->notifyDeclined($invitation);
        }
    }

    /** El anfitrión invita por nombre de usuario. Reinvitar a quien ya tiene una invitación pendiente no repite el aviso. */
    public function invite(StopGame $game, string $hostId, string $username) : StopInvitation
    {
        $room = StopRoom::query()->findOrFail($game->room_id);
        if ((string) $room->host_id !== $hostId) {
            throw StopException::notHostFor($game->hasPlayer($hostId));
        }

        if ($game->status !== StopGameStatus::WAITING->value) {
            throw StopException::gameNotJoinable();
        }

        $invitee = $this->resolveInvitee($game, $hostId, $username);

        // Un jugador anfitrión no reinvita a quien ya lo rechazó ni invita sin límite a desconocidos.
        $this->hosting->assertCanInvite(User::query()->findOrFail($hostId), (string) $invitee->id);

        [$record, $isNew] = $this->storeInvitation($game, $hostId, $invitee);
        if ($isNew) {
            $this->notify($record, $room, $hostId);
        }

        return $record;
    }

    /**
     * Invitaciones pendientes de un jugador a salas que siguen esperando (las más nuevas primero).
     *
     * @return list<array{id: string, game_id: string, title: string, locale: string, host: string, players: int, max_players: int, rounds: int, round_seconds: int}>
     */
    public function pendingFor(string $userId) : array
    {
        $oldest = now()->subMinutes((int) config('stop.waiting_ttl_minutes'));
        $invitations = StopInvitation::query()->where('invitee_id', $userId)->where('status', StopInvitation::PENDING)
            ->whereIn('game_id', StopGame::query()->where('status', StopGameStatus::WAITING->value)->where('created_at', '>=', $oldest)->select('id'))
            ->orderByDesc('id')->limit((int) config('stop.invitations.max_listed'))->get();
        if ($invitations->isEmpty()) {
            return [];
        }

        $games = StopGame::query()->whereIn('id', $invitations->pluck('game_id'))->get()->keyBy('id');
        $rooms = StopRoom::query()->whereIn('id', $games->pluck('room_id'))->get()->keyBy('id');
        $counts = StopPlayer::query()->whereIn('game_id', $games->keys())->selectRaw('game_id, COUNT(*) as n')->groupBy('game_id')->pluck('n', 'game_id');
        $hosts = User::query()->whereIn('id', $rooms->pluck('host_id')->unique())->get()->mapWithKeys(fn (User $u) => [(string) $u->id => StopDisplayName::for($u, 'Anfitrión')]);

        $out = [];
        foreach ($invitations as $invitation) {
            $game = $games[$invitation->game_id];
            $room = $rooms[$game->room_id];
            $out[] = [
                'id' => (string) $invitation->id,
                'game_id' => (string) $game->id,
                'title' => $room->title,
                'locale' => $room->locale,
                'host' => $hosts[(string) $room->host_id] ?? 'Anfitrión',
                'players' => (int) ($counts[$game->id] ?? 0),
                'max_players' => (int) $room->max_players,
                'rounds' => (int) $room->rounds_count,
                'round_seconds' => (int) $room->round_seconds,
            ];
        }

        return $out;
    }

    private function notify(StopInvitation $invitation, StopRoom $room, string $hostId) : void
    {
        try {
            $host = User::query()->find($hostId);
            $this->notifications->createStopInvitationNotification(
                (string) $invitation->invitee_id,
                $host ? StopDisplayName::for($host, 'Anfitrión') : 'Anfitrión',
                $room->title,
            );
        } catch (Throwable $e) {
            Log::warning('Stop: no se pudo avisar de la invitación', ['error' => $e->getMessage()]);
        }
    }

    /** Avisa al anfitrión (solo el nombre de usuario de quien rechazó). Secundario: si falla, el rechazo ya quedó guardado. */
    private function notifyDeclined(StopInvitation $invitation) : void
    {
        try {
            $game = StopGame::query()->find($invitation->game_id);
            $room = $game ? StopRoom::query()->find($game->room_id) : null;
            $invitee = User::query()->find($invitation->invitee_id);
            if ($room && $invitee) {
                $this->notifications->createStopInvitationDeclinedNotification((string) $room->host_id, StopDisplayName::for($invitee, 'Un jugador'), $room->title);
            }
        } catch (Throwable $e) {
            Log::warning('Stop: no se pudo avisar del rechazo', ['error' => $e->getMessage()]);
        }
    }

    private function pendingOf(string $invitationId, string $userId) : StopInvitation
    {
        $invitation = StopInvitation::query()->whereKey($invitationId)->where('invitee_id', $userId)->where('status', StopInvitation::PENDING)->first();
        if (! $invitation) {
            throw StopException::invitationNotFound();
        }

        return $invitation;
    }

    /** El aviso es secundario: si falla (Reverb, Telegram), la invitación sigue en pie y se ve en la pantalla de Stop. */

    /** El invitado por nombre de usuario: existe, no es el anfitrión, no está ya en la sala ni fue expulsado de ella. */
    private function resolveInvitee(StopGame $game, string $hostId, string $username) : User
    {
        // Exacto primero (usa el índice de username); la comparación sin distinguir mayúsculas solo se hace si no acierta.
        $name = trim($username);
        $invitee = User::query()->where('username', $name)->first()
            ?? User::query()->whereRaw('LOWER(username) = ?', [mb_strtolower($name)])->first();
        if (! $invitee) {
            throw StopException::inviteeNotFound();
        }

        if ((string) $invitee->id === $hostId) {
            throw StopException::cannotInviteSelf();
        }

        if (StopPlayer::query()->where(['game_id' => $game->id, 'user_id' => $invitee->id])->exists()) {
            throw StopException::alreadyInGame();
        }

        if (StopGameBan::query()->where(['game_id' => $game->id, 'user_id' => $invitee->id])->exists()) {
            throw StopException::removedFromRoom();
        }

        return $invitee;
    }

    /**
     * Crea o reabre la invitación con la partida bloqueada (dos invitaciones simultáneas no se saltan el tope).
     *
     * @return array{0: StopInvitation, 1: bool} la invitación y si hay que avisar al invitado
     */
    private function storeInvitation(StopGame $game, string $hostId, User $invitee) : array
    {
        return DB::transaction(function() use ($game, $hostId, $invitee) : array {
            StopGame::query()->lockForUpdate()->findOrFail($game->id);

            $existing = StopInvitation::query()->where(['game_id' => $game->id, 'invitee_id' => $invitee->id])->first();
            if ($existing) {
                if ($existing->status === StopInvitation::DECLINED) {
                    throw StopException::invitationDeclined();
                }

                // Aceptó, salió de la sala y el anfitrión lo reinvita (ya comprobamos que no está dentro): se reabre y se avisa.
                if ($existing->status !== StopInvitation::PENDING) {
                    $existing->update(['status' => StopInvitation::PENDING, 'responded_at' => null]);

                    return [$existing, true];
                }

                return [$existing, false];
            }

            if (StopInvitation::query()->where('game_id', $game->id)->count() >= (int) config('stop.invitations.max_per_game')) {
                throw StopException::tooManyInvitations();
            }

            return [StopInvitation::create(['game_id' => $game->id, 'inviter_id' => $hostId, 'invitee_id' => $invitee->id, 'status' => StopInvitation::PENDING]), true];
        });
    }
}
