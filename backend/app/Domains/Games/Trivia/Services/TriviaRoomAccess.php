<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Models\User;
use App\Services\Auth\RoleAuthorizationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Quién puede ver una sala o partida de Trivia en vivo (páginas de juego y canales privados de tiempo real).
 *
 * La pregunta abierta y su temporizador solo son para los inscritos: quien no pagó la entrada no puede
 * mirar la partida ni recibir las preguntas, porque se las podría pasar a quien sí juega.
 */
final class TriviaRoomAccess
{
    /** Vigencia de un acceso concedido en caché: cubre el aluvión de autorizaciones de canal al empezar la partida. */
    private const GRANT_TTL = 30;

    /** Un jugador que sale pierde el acceso en caché de inmediato (no tendría que esperar a que venza). */
    public static function forget(string $userId, string $roomId) : void
    {
        Cache::forget(self::grantKey($userId, $roomId));
    }

    private static function grantKey(string $userId, string $roomId) : string
    {
        return "trivia:access:{$roomId}:{$userId}";
    }

    public function __construct(private readonly RoleAuthorizationService $roles)
    {
    }

    public function canAccessGame(User $user, string $gameId) : bool
    {
        // La sala de una partida no cambia nunca: se recuerda para no consultarla en cada autorización.
        $roomId = Cache::remember("trivia:game-room:{$gameId}", 3600, fn () => DB::connection('pgsql_trivia')->table('trivia_games')->where('id', $gameId)->value('room_id'));

        return $roomId !== null && $this->canAccessRoom($user, (string) $roomId);
    }

    /** Inscrito activo en la sala (no abandonó), su anfitrión, o admin/superadmin. */
    public function canAccessRoom(User $user, string $roomId) : bool
    {
        // Solo se recuerdan los accesos concedidos (nunca los negados: quien acaba de inscribirse debe poder entrar ya).
        // Al empezar la partida, los 1000 jugadores autorizan el canal de la sala a la vez.
        if (Cache::has(self::grantKey((string) $user->id, $roomId))) {
            return true;
        }

        if ($this->check($user, $roomId)) {
            Cache::put(self::grantKey((string) $user->id, $roomId), 1, self::GRANT_TTL);

            return true;
        }

        return false;
    }

    /** Resultados finales: además de los inscritos, quien tenga puntaje en la partida. */
    public function canViewResults(User $user, string $gameId) : bool
    {
        if ($this->canAccessGame($user, $gameId)) {
            return true;
        }

        return DB::connection('pgsql_trivia')->table('trivia_scores')
            ->where('game_id', $gameId)->where('player_id', (string) $user->id)->exists();
    }

    private function check(User $user, string $roomId) : bool
    {
        if ($this->roles->hasAnyRole($user, ['admin', 'superadmin'])) {
            return true;
        }

        $pgsql = DB::connection('pgsql_trivia');

        if ($pgsql->table('trivia_rooms')->where('id', $roomId)->where('host_id', (string) $user->id)->exists()) {
            return true;
        }

        return $pgsql->table('trivia_participants')
            ->where('room_id', $roomId)
            ->where('user_id', (string) $user->id)
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['abandoned'])
            ->exists();
    }
}
