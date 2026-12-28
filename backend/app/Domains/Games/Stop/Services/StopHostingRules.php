<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopInvitation;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Models\User;
use App\Services\Auth\RoleAuthorizationService;

/**
 * Quién puede abrir salas de Stop y con qué límites. Admin y superadmin crean como siempre (públicas, hasta 50
 * jugadores). Un jugador puede crear salas **privadas** para jugar con amigos, con límites pensados para que no se use
 * para molestar: correo verificado, cuenta con algo de antigüedad, pocas salas abiertas a la vez y al día, tope de
 * jugadores, título sin palabras prohibidas, tope de invitaciones por día y sin reinvitar a quien ya rechazó.
 *
 * Las salas de jugadores nunca salen en el lobby público (son privadas): para entrar hace falta el código o una
 * invitación. Stop sigue sin cuotas ni premios: crear sala no mueve dinero.
 */
final class StopHostingRules
{
    public function __construct(private readonly RoleAuthorizationService $roles)
    {
    }

    /** Reinvitar a quien ya rechazó a este anfitrión (en cualquier sala) y el tope diario de invitaciones: solo para jugadores. */
    public function assertCanInvite(User $host, string $inviteeId) : void
    {
        if ($this->isStaff($host)) {
            return;
        }

        if (StopInvitation::query()->where(['inviter_id' => $host->id, 'invitee_id' => $inviteeId, 'status' => StopInvitation::DECLINED])->exists()) {
            throw StopException::invitationDeclined();
        }

        $today = StopInvitation::query()->where('inviter_id', $host->id)->where('created_at', '>=', now()->subDay())->count();
        if ($today >= (int) config('stop.player_rooms.max_invitations_per_day')) {
            throw StopException::tooManyInvitationsToday();
        }
    }

    /** Si puede abrir otra sala ahora. Si no, lanza el motivo. El personal solo tiene el tope general de salas abiertas. */
    public function assertCanOpenRoom(User $user) : void
    {
        $general = (int) config('stop.max_open_rooms_per_host');

        if ($this->isStaff($user)) {
            $this->assertOpenLimit((string) $user->id, $general);

            return;
        }

        $this->assertMayHost($user);
        $this->assertOpenLimit((string) $user->id, min($general, (int) config('stop.player_rooms.max_open')));

        $today = StopRoom::query()->where('host_id', $user->id)->where('is_practice', false)->where('created_at', '>=', now()->subDay())->count();
        if ($today >= (int) config('stop.player_rooms.max_per_day')) {
            throw StopException::tooManyRoomsToday();
        }
    }

    /** Si el usuario puede ver el formulario de crear sala (el servidor lo vuelve a comprobar al crear). */
    public function canHost(User $user) : bool
    {
        if ($this->isStaff($user)) {
            return true;
        }

        try {
            $this->assertMayHost($user);
        } catch (StopException) {
            return false;
        }

        return true;
    }

    /** Ajustes que puede tener la sala: el personal, los que pide; un jugador, solo privada y con tope de jugadores. */
    public function constrain(User $user, array $attributes) : array
    {
        if ($this->isStaff($user)) {
            return $attributes;
        }

        $attributes['visibility'] = 'private';
        $attributes['max_players'] = min((int) ($attributes['max_players'] ?? PHP_INT_MAX), (int) config('stop.player_rooms.max_players'));

        return $attributes;
    }

    public function isStaff(User $user) : bool
    {
        return $this->roles->hasAnyRole($user, ['admin', 'superadmin']);
    }

    /**
     * Título de una sala de jugador: texto plano, sin etiquetas ni caracteres de control, y sin palabras prohibidas
     * (`stop.blocked_words`). El del personal no se toca.
     */
    public function title(User $user, string $title) : string
    {
        if ($this->isStaff($user)) {
            return $title;
        }

        $clean = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', strip_tags($title)));
        if ($clean === '') {
            throw StopException::titleNotAllowed();
        }

        $normalized = StopWordNormalizer::normalize($clean);
        foreach ((array) config('stop.blocked_words') as $blocked) {
            if ($blocked !== '' && preg_match('/(^| )' . preg_quote((string) $blocked, '/') . '( |$)/u', $normalized) === 1) {
                throw StopException::titleNotAllowed();
            }
        }

        return $clean;
    }

    private function assertMayHost(User $user) : void
    {
        if (! config('stop.player_rooms.enabled')) {
            throw StopException::roomCreationNotAllowed();
        }

        if (! $user->hasVerifiedEmail()) {
            throw StopException::hostEmailUnverified();
        }

        $minHours = (int) config('stop.player_rooms.min_account_age_hours');
        if ($minHours > 0 && $user->created_at !== null && $user->created_at->gt(now()->subHours($minHours))) {
            throw StopException::hostAccountTooNew();
        }
    }

    private function assertOpenLimit(string $hostId, int $max) : void
    {
        $open = StopRoom::query()->where('host_id', $hostId)->where('status', StopGameStatus::WAITING->value)->count();
        if ($open >= $max) {
            throw StopException::tooManyOpenRooms();
        }
    }
}
