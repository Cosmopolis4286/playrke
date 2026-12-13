<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Models\User;
use App\Services\Auth\RoleAuthorizationService;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Reglas de acceso a salas privadas de Trivia.
 *
 * El código de acceso ES la invitación: quien lo tiene (por enlace o
 * escribiéndolo en "Tengo un código") puede ver la sala de espera y unirse.
 * Por eso:
 *  - el código privado es largo y aleatorio (8 de 31 símbolos ≈ 8,5·10¹¹
 *    combinaciones, sin caracteres ambiguos);
 *  - todo acceso por id de sala exige además el código (el id de un snowflake
 *    es predecible, no puede ser prueba de acceso);
 *  - los intentos fallidos se bloquean por usuario, para impedir adivinarlo.
 */
final class TriviaPrivateRoomAccess
{
    /** Sin 0/O, 1/I/L: el código se dicta y se teclea a mano. */
    public const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    public const CODE_LENGTH = 8;

    private const LOCKOUT_SECONDS = 900;

    private const MAX_FAILED_ATTEMPTS = 5;

    /**
     * Quita espacios y guiones ("k7m3-9qxa" → "K7M39QXA").
     */
    public static function normalize(string $code) : string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    /**
     * Comprueba que el usuario puede entrar a la sala con el código recibido.
     * Las salas públicas no piden nada; el anfitrión y los administradores
     * entran siempre.
     *
     * @throws TriviaRoomException 403 si el código no coincide, 429 si está bloqueado
     */
    public function assertCanJoin(TriviaRoom $room, User $user, ?string $code) : void
    {
        if (! $room->isPrivate() || $this->bypasses($room, $user)) {
            return;
        }

        $this->assertNotLocked($user);

        $provided = self::normalize((string) $code);

        if ($provided === '' || ! hash_equals(self::normalize($room->code), $provided)) {
            $this->registerFailure($user);

            throw TriviaRoomException::invalidAccessCode();
        }

        RateLimiter::clear($this->key($user));
    }

    /**
     * Código único (entre todas las salas) para una sala privada.
     */
    public function generateCode() : string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;

        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $max)];
            }
        } while (TriviaRoom::withTrashed()->where('code', $code)->exists());

        return $code;
    }

    /**
     * "Tengo un código": resuelve la sala (en espera o en juego) de un código.
     *
     * @throws TriviaRoomException 403 si no existe, 429 si el usuario está bloqueado
     */
    public function resolveByCode(User $user, string $code) : TriviaRoom
    {
        $this->assertNotLocked($user);

        $normalized = self::normalize($code);

        $room = $normalized === ''
            ? null
            : TriviaRoom::whereRaw('upper(code) = ?', [$normalized])
                ->whereIn('status', ['waiting', 'playing'])
                ->first();

        if (! $room) {
            $this->registerFailure($user);

            throw TriviaRoomException::invalidAccessCode();
        }

        RateLimiter::clear($this->key($user));

        return $room;
    }

    private function assertNotLocked(User $user) : void
    {
        if (RateLimiter::tooManyAttempts($this->key($user), self::MAX_FAILED_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($this->key($user)) / 60);

            throw TriviaRoomException::tooManyCodeAttempts(max(1, $minutes));
        }
    }

    private function bypasses(TriviaRoom $room, User $user) : bool
    {
        return (string) $user->id === (string) $room->host_id
            || app(RoleAuthorizationService::class)->hasAnyRole($user, ['superadmin', 'admin']);
    }

    private function key(User $user) : string
    {
        return 'trivia-private-code:' . $user->id;
    }

    private function registerFailure(User $user) : void
    {
        RateLimiter::hit($this->key($user), self::LOCKOUT_SECONDS);
    }
}
