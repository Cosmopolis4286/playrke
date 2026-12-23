<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Models\User;
use App\Services\Auth\RoleAuthorizationService;
use Illuminate\Support\Facades\DB;

/**
 * Quién puede ver una sala o partida de Trivia en vivo (páginas de juego y canales privados de tiempo real).
 *
 * La pregunta abierta y su temporizador solo son para los inscritos: quien no pagó la entrada no puede
 * mirar la partida ni recibir las preguntas, porque se las podría pasar a quien sí juega.
 */
final class TriviaRoomAccess
{
    public function __construct(private readonly RoleAuthorizationService $roles)
    {
    }

    public function canAccessGame(User $user, string $gameId) : bool
    {
        $roomId = DB::connection('pgsql_trivia')->table('trivia_games')->where('id', $gameId)->value('room_id');

        return $roomId !== null && $this->canAccessRoom($user, (string) $roomId);
    }

    /** Inscrito activo en la sala (no abandonó), su anfitrión, o admin/superadmin. */
    public function canAccessRoom(User $user, string $roomId) : bool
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

    /** Resultados finales: además de los inscritos, quien tenga puntaje en la partida. */
    public function canViewResults(User $user, string $gameId) : bool
    {
        if ($this->canAccessGame($user, $gameId)) {
            return true;
        }

        return DB::connection('pgsql_trivia')->table('trivia_scores')
            ->where('game_id', $gameId)->where('player_id', (string) $user->id)->exists();
    }
}
