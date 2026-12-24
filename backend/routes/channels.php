<?php

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

// Private User Channel
Broadcast::channel('App.Models.User.{id}', function($user, $id) {
    return (int) $user->id === (int) $id;
});

// Public Bingo Room Channels (no authentication required)
Broadcast::channel('bingo.room.{roomId}', function() {
    return true; // Public channel - anyone can listen
});

// Public Bingo Lobby Channel (no authentication required)
// Notifica activación/desactivación de salas para la vista de game-rooms.
Broadcast::channel('bingo.lobby', function() {
    return true; // Public channel - anyone can listen
});

// Canal público del feed de ganancias en vivo (toda la plataforma, cualquier juego/premio).
Broadcast::channel('platform.win-events', function() {
    return true; // Public channel - anyone can listen
});

// Private Bingo Player Channel (authenticated users only)
Broadcast::channel('bingo.player.{userId}', function($user, $userId) {
    return (int) $user->id === (int) $userId;
});

// Canal privado para admins/superadmins/tesorería: movimientos de billetera pendientes
Broadcast::channel('admins.wallet-movements', function($user) {
    return $user->hasRole(['admin', 'superadmin', 'treasurer']);
});

// Canal privado para admins/superadmins: actividad general del sistema (altas de usuario, ventas)
Broadcast::channel('admins.activity', function($user) {
    return $user->hasRole(['admin', 'superadmin']);
});

// Canal privado de actividad propia de un seller/commerce (ventas de cartones de sus salas)
Broadcast::channel('creators.activity.{userId}', function($user, $userId) {
    return (string) $user->id === (string) $userId || $user->hasRole(['admin', 'superadmin']);
});

// Canal privado de actividad propia de una Subsidiary (ventas de cartones
// de sus vendedores) — distinto de creators.activity.{userId}, que solo
// notifica a quien CREA la sala (Commerce); una Subsidiary nunca crea
// salas, así que necesita su propio canal alimentado desde el mismo evento
// BingoCardSold cuando el vendedor pertenece a su agencia.
Broadcast::channel('subsidiary.activity.{userId}', function($user, $userId) {
    return (string) $user->id === (string) $userId || $user->hasRole(['admin', 'superadmin']);
});

// Trivia en vivo: preguntas, cierres, pausas y lista de inscritos viajan por canales PRIVADOS.
// Solo los inscritos activos de la sala, su anfitrión y admin/superadmin pueden suscribirse;
// con canales públicos cualquiera con el id de la sala leía cada pregunta en tiempo real.
Broadcast::channel('trivia.room.{roomId}', function($user, $roomId) {
    return app(\App\Domains\Games\Trivia\Services\TriviaRoomAccess::class)->canAccessRoom($user, (string) $roomId);
});

Broadcast::channel('trivia.game.{gameId}', function($user, $gameId) {
    return app(\App\Domains\Games\Trivia\Services\TriviaRoomAccess::class)->canAccessGame($user, (string) $gameId);
});

// Lobby de Stop: avisos de salas públicas abiertas. Cualquier usuario autenticado, mientras Stop esté activo
// (el aviso solo trae lo que ya muestra GET /stop/lobby; las salas privadas nunca se emiten).
Broadcast::channel('stop.lobby', fn () => (bool) config('stop.enabled'));

// Stop en vivo: solo los jugadores de la partida y su anfitrión (las respuestas
// de todos viajan por aquí al cerrar cada ronda).
Broadcast::channel('stop.game.{gameId}', function($user, $gameId) {
    return \App\Domains\Games\Stop\Models\StopPlayer::query()->where(['game_id' => $gameId, 'user_id' => $user->id])->exists()
        || \App\Domains\Games\Stop\Models\StopRoom::query()
            ->whereIn('id', \App\Domains\Games\Stop\Models\StopGame::query()->where('id', $gameId)->select('room_id'))
            ->where('host_id', $user->id)->exists();
});

// Canal privado de resultados individuales de Trivia (solo el propio jugador)
Broadcast::channel('trivia.player.{userId}', function($user, $userId) {
    return (string) $user->id === (string) $userId;
});

// Presence Channel for Bingo Room (shows who's online).
// El canal es privado: reutiliza la misma policy HTTP que protege el estado
// de la partida para no revelar nombres/usuarios de salas ajenas.
Broadcast::channel('bingo.room.{roomId}.presence', function($user, $roomId) {
    $room = BingoRoom::find($roomId);

    if (! $room || ! Gate::forUser($user)->allows('viewGame', $room)) {
        return false;
    }

    return [
        'id' => (string) $user->id,
        'name' => trim($user->first_name . ' ' . $user->last_name),
        'username' => $user->username,
    ];
});

// Presence Channel global: cualquier usuario autenticado se une al cargar la SPA,
// permite que los dashboards de Admin/SuperAdmin cuenten usuarios en línea en vivo.
Broadcast::channel('online-users', function($user) {
    return [
        'id' => (string) $user->id,
        'username' => $user->username,
    ];
});
