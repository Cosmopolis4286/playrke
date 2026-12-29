<?php

/*
|--------------------------------------------------------------------------
| Stop (Basta / Tutti Frutti)
|--------------------------------------------------------------------------
| JSON para el cliente de Stop; el tiempo real va por el canal privado
| `stop.game.{gameId}`. Apagado por defecto (EnsureStopEnabled / STOP_ENABLED).
*/

use App\Http\Controllers\Games\Stop\StopAdminRoomsController;
use App\Http\Controllers\Games\Stop\StopGameController;
use App\Http\Controllers\Games\Stop\StopInvitationController;
use App\Http\Controllers\Games\Stop\StopMetricsController;
use App\Http\Controllers\Games\Stop\StopPageController;
use App\Http\Controllers\Games\Stop\StopReportController;
use App\Http\Controllers\Games\Stop\StopRoundController;
use App\Http\Controllers\Games\Stop\StopStatsController;
use App\Http\Controllers\Games\Stop\StopWordController;
use Illuminate\Support\Facades\Route;

Route::prefix('stop')->name('stop.')->middleware('auth')->group(function() {
    // Páginas (Inertia)
    Route::get('/', [StopPageController::class, 'index'])->name('index');
    Route::get('/play/{gameId}', [StopPageController::class, 'play'])->name('play');

    // Crear sala: admin/superadmin (públicas o privadas) y jugadores (solo privadas, con límites: ver StopHostingRules).
    Route::post('/games', [StopGameController::class, 'store'])->middleware('throttle:stop-join')->name('games.store');
    // Práctica en solitario contra bots: cualquier jugador (no cuenta para el ranking).
    Route::post('/practice', [StopGameController::class, 'practice'])->middleware('throttle:stop-join')->name('practice');
    Route::post('/join', [StopGameController::class, 'join'])->middleware('throttle:stop-join')->name('games.join');
    Route::get('/lobby', [StopGameController::class, 'lobby'])->middleware('throttle:stop-lobby')->name('lobby');
    Route::post('/games/{gameId}/join', [StopGameController::class, 'joinPublic'])->middleware('throttle:stop-join')->name('games.join-public');
    Route::get('/games/{gameId}', [StopGameController::class, 'show'])->middleware('throttle:stop-state')->name('games.show');
    Route::post('/games/{gameId}/cancel', [StopGameController::class, 'cancel'])->name('games.cancel');
    Route::post('/games/{gameId}/leave', [StopGameController::class, 'leave'])->name('games.leave');
    Route::post('/games/{gameId}/rematch', [StopGameController::class, 'rematch'])->middleware('throttle:stop-join')->name('games.rematch');
    Route::post('/games/{gameId}/rematch/join', [StopGameController::class, 'joinRematch'])->middleware('throttle:stop-join')->name('games.rematch.join');
    // El anfitrión expulsa a un jugador mientras la sala espera.
    Route::post('/games/{gameId}/players/{userId}/kick', [StopGameController::class, 'kick'])->middleware('throttle:stop-invite')->name('games.kick');
    Route::post('/games/{gameId}/start', [StopGameController::class, 'start'])->name('games.start');

    // Estadísticas propias y ranking.
    Route::get('/stats', [StopStatsController::class, 'show'])->middleware('throttle:stop-lobby')->name('stats');

    // Invitaciones directas: el anfitrión invita por usuario; el invitado acepta (entra aunque sea privada) o rechaza.
    Route::get('/invitations', [StopInvitationController::class, 'index'])->middleware('throttle:stop-lobby')->name('invitations.index');
    Route::post('/games/{gameId}/invitations', [StopInvitationController::class, 'store'])->middleware('throttle:stop-invite')->name('invitations.store');
    Route::post('/invitations/{invitationId}/accept', [StopInvitationController::class, 'accept'])->middleware('throttle:stop-join')->name('invitations.accept');
    Route::post('/invitations/{invitationId}/decline', [StopInvitationController::class, 'decline'])->middleware('throttle:stop-join')->name('invitations.decline');

    Route::put('/rounds/{roundId}/answer', [StopRoundController::class, 'answer'])->middleware('throttle:stop-answer')->name('rounds.answer');
    Route::post('/rounds/{roundId}/stop', [StopRoundController::class, 'stop'])->middleware('throttle:stop-answer')->name('rounds.stop');

    // Reportar la respuesta de otro jugador (solo quien juega esa partida, en la revisión)
    Route::post('/answers/{answerId}/report', [StopReportController::class, 'store'])->middleware('throttle:stop-answer')->name('answers.report');

    // Votación de palabras desconocidas (solo quien las vio en una ronda cerrada)
    Route::post('/words/{wordId}/vote', [StopWordController::class, 'vote'])->middleware('throttle:stop-answer')->name('words.vote');

    // Moderación del diccionario (admin)
    Route::middleware('role:admin,superadmin')->prefix('admin')->name('admin.')->group(function() {
        Route::get('/health', [StopGameController::class, 'health'])->name('health');
        Route::get('/metrics', [StopMetricsController::class, 'page'])->name('metrics');
        Route::get('/metrics/data', [StopMetricsController::class, 'data'])->middleware('throttle:30,1')->name('metrics.data');
        // Moderar salas abiertas: cerrar una sala o expulsar a un jugador.
        Route::get('/rooms', [StopAdminRoomsController::class, 'index'])->name('rooms');
        Route::post('/rooms/{gameId}/close', [StopAdminRoomsController::class, 'close'])->middleware('throttle:30,1')->name('rooms.close');
        Route::post('/rooms/{gameId}/players/{userId}/remove', [StopAdminRoomsController::class, 'removePlayer'])->middleware('throttle:30,1')->name('rooms.remove');
        Route::get('/words', [StopWordController::class, 'queue'])->name('words');
        Route::put('/words/{wordId}', [StopWordController::class, 'moderate'])->name('words.moderate');
    });
});
