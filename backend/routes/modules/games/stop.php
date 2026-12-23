<?php

/*
|--------------------------------------------------------------------------
| Stop (Basta / Tutti Frutti)
|--------------------------------------------------------------------------
| JSON para el cliente de Stop; el tiempo real va por el canal privado
| `stop.game.{gameId}`. Apagado por defecto (EnsureStopEnabled / STOP_ENABLED).
*/

use App\Http\Controllers\Games\Stop\StopGameController;
use App\Http\Controllers\Games\Stop\StopPageController;
use App\Http\Controllers\Games\Stop\StopRoundController;
use Illuminate\Support\Facades\Route;

Route::prefix('stop')->name('stop.')->middleware('auth')->group(function() {
    // Páginas (Inertia)
    Route::get('/', [StopPageController::class, 'index'])->name('index');
    Route::get('/play/{gameId}', [StopPageController::class, 'play'])->name('play');

    // Crear sala: solo admin/superadmin, como en Trivia.
    Route::post('/games', [StopGameController::class, 'store'])->middleware('role:admin,superadmin')->name('games.store');
    Route::post('/join', [StopGameController::class, 'join'])->name('games.join');
    Route::get('/games/{gameId}', [StopGameController::class, 'show'])->name('games.show');
    Route::post('/games/{gameId}/start', [StopGameController::class, 'start'])->name('games.start');

    Route::put('/rounds/{roundId}/answer', [StopRoundController::class, 'answer'])->middleware('throttle:stop-answer')->name('rounds.answer');
    Route::post('/rounds/{roundId}/stop', [StopRoundController::class, 'stop'])->middleware('throttle:stop-answer')->name('rounds.stop');
});
