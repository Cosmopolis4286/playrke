<?php

/*
|--------------------------------------------------------------------------
| Trivia Game Routes
|--------------------------------------------------------------------------
| Rutas para el juego de trivia individual y multiusuario
| Organizadas por responsabilidades siguiendo el patrón de Bingo
*/

use App\Http\Controllers\Games\Bingo\Player\ResponsibleGamingController;
use App\Http\Controllers\Games\Trivia\Game\TriviaAnswerController;
use App\Http\Controllers\Games\Trivia\Game\TriviaBattleAbilityController;
use App\Http\Controllers\Games\Trivia\Game\TriviaDailyController;
use App\Http\Controllers\Games\Trivia\Game\TriviaGameController;
use App\Http\Controllers\Games\Trivia\Game\TriviaGamesController;
use App\Http\Controllers\Games\Trivia\Game\TriviaPauseController;
use App\Http\Controllers\Games\Trivia\Game\TriviaPowerUpController;
use App\Http\Controllers\Games\Trivia\Game\TriviaPracticeController;
use App\Http\Controllers\Games\Trivia\Game\TriviaPvpController;
use App\Http\Controllers\Games\Trivia\Game\TriviaQuestionReportController;
use App\Http\Controllers\Games\Trivia\Game\TriviaStartController;
use App\Http\Controllers\Games\Trivia\Question\TriviaQuestionController;
use App\Http\Controllers\Games\Trivia\Question\TriviaQuestionReportReviewController;
use App\Http\Controllers\Games\Trivia\Report\TriviaMetricsController;
use App\Http\Controllers\Games\Trivia\Report\TriviaReportController;
use App\Http\Controllers\Games\Trivia\Room\TriviaPrizeDisputeController;
use App\Http\Controllers\Games\Trivia\Room\TriviaPvpAdminController;
use App\Http\Controllers\Games\Trivia\Room\TriviaRoomAdminController;
use Illuminate\Support\Facades\Route;

// ====================================
// RUTAS DE SALAS MULTIUSUARIO (ADMIN)
// ====================================
// Nuevo sistema Domain-Driven (TriviaRoom en PostgreSQL + Redis)
Route::prefix('trivia-rooms')->name('trivia-rooms-admin.')->middleware(['auth', 'role:admin,superadmin'])->group(function() {
    Route::get('/', [TriviaRoomAdminController::class, 'index'])->name('index');
    Route::get('/create', [TriviaRoomAdminController::class, 'create'])->name('create');
    Route::post('/', [TriviaRoomAdminController::class, 'store'])->name('store');
    Route::get('/{id}', [TriviaRoomAdminController::class, 'show'])->name('show');
    Route::get('/{id}/edit', [TriviaRoomAdminController::class, 'edit'])->name('edit');
    Route::put('/{id}', [TriviaRoomAdminController::class, 'update'])->name('update');
    Route::delete('/{id}', [TriviaRoomAdminController::class, 'destroy'])->name('destroy');
    Route::post('/{id}/force-close', [TriviaRoomAdminController::class, 'forceClose'])->name('force-close');
    // Sala privada: emite un código nuevo (el enlace anterior deja de servir).
    Route::post('/{id}/regenerate-code', [TriviaRoomAdminController::class, 'regenerateCode'])->name('regenerate-code');

    // Disputar/revertir un premio ya pagado (prize_status=claimed → disputed)
    Route::post('/{roomId}/participants/{participantId}/dispute', [TriviaPrizeDisputeController::class, 'store'])
        ->name('participants.dispute');
});

// Configuración de Trivia PvP (entradas, mesas, comisión y reparto): solo admin/superadmin. Mueve dinero: cada cambio queda auditado.
Route::prefix('trivia-pvp-admin')->name('trivia-pvp-admin.')->middleware(['auth', 'role:admin,superadmin'])->group(function() {
    Route::get('/', [TriviaPvpAdminController::class, 'show'])->name('show');
    Route::put('/', [TriviaPvpAdminController::class, 'update'])->name('update');
    Route::delete('/', [TriviaPvpAdminController::class, 'reset'])->name('reset');
});

// ====================================
// RUTAS DE PREGUNTAS - BANCO GLOBAL (ADMIN)
// roomId="all" → banco completo; roomId={id} → filtro futuro por sala
// ====================================
Route::prefix('trivia-questions')->name('trivia-questions.')->middleware(['auth', 'role:admin,superadmin'])->group(function() {
    // Reportes de jugadores sobre preguntas del banco (revisión humana).
    Route::get('/reports', [TriviaQuestionReportReviewController::class, 'index'])->name('reports');
    Route::post('/reports/{questionId}/resolve', [TriviaQuestionReportReviewController::class, 'resolve'])->name('reports.resolve');

    Route::get('/room/{roomId}', [TriviaQuestionController::class, 'index'])->name('index');
    Route::get('/room/{roomId}/create', [TriviaQuestionController::class, 'create'])->name('create');
    Route::post('/room/{roomId}', [TriviaQuestionController::class, 'store'])->name('store');
    Route::get('/room/{roomId}/{questionId}/edit', [TriviaQuestionController::class, 'edit'])->name('edit');
    Route::put('/room/{roomId}/{questionId}', [TriviaQuestionController::class, 'update'])->name('update');
    Route::delete('/room/{roomId}/{questionId}', [TriviaQuestionController::class, 'destroy'])->name('destroy');
    Route::post('/room/{roomId}/import', [TriviaQuestionController::class, 'import'])->name('import');
    Route::patch('/room/{roomId}/{questionId}/toggle-active', [TriviaQuestionController::class, 'toggleActive'])->name('toggle-active');
});

// ====================================
// RUTAS DE JUEGO (USUARIOS — solo rol player)
// 'verified': unirse a sala cobra la entrada (ver JoinRoomAction) — un
// email sin verificar no debe poder mover dinero real.
// ====================================
Route::prefix('trivia-game')->name('trivia-games.')->middleware(['auth', 'verified', 'role:player'])->group(function() {
    // Unirse a sala (nuevo sistema — solo players)
    Route::post('/room/{id}/join', [TriviaGameController::class, 'join'])->middleware('throttle:trivia-join')->name('join');

    // Enviar respuesta durante una partida activa
    Route::post('/game/{gameId}/answer', [TriviaAnswerController::class, 'store'])->middleware('throttle:trivia-answer')->name('game.answer');

    // Resultado propio de la pregunta recién cerrada (acierto, puntos, puntaje): cada cliente lo pide al recibir el cierre.
    Route::get('/game/{gameId}/my-result', [TriviaAnswerController::class, 'result'])->middleware('throttle:trivia-result')->name('game.my-result');

    // Reto diario: en solitario, mismas preguntas para todos ese día, sin dinero.
    Route::get('/daily', [TriviaDailyController::class, 'show'])->name('daily');
    Route::post('/daily/begin', [TriviaDailyController::class, 'begin'])->middleware('throttle:trivia-daily')->name('daily.begin');
    Route::post('/daily/answer', [TriviaDailyController::class, 'answer'])->middleware('throttle:trivia-daily')->name('daily.answer');

    // Práctica contra bots: en solitario, rivales simulados por el servidor, sin dinero ni estadísticas.
    Route::get('/practice', [TriviaPracticeController::class, 'show'])->name('practice');
    Route::post('/practice/start', [TriviaPracticeController::class, 'start'])->middleware('throttle:trivia-daily')->name('practice.start');
    Route::post('/practice/begin', [TriviaPracticeController::class, 'begin'])->middleware('throttle:trivia-daily')->name('practice.begin');
    Route::post('/practice/answer', [TriviaPracticeController::class, 'answer'])->middleware('throttle:trivia-daily')->name('practice.answer');

    // Partida rápida PvP: el jugador elige entrada y mesa (contrincantes); el pozo es entrada × jugadores menos la comisión.
    Route::get('/pvp', [TriviaPvpController::class, 'show'])->name('pvp');
    Route::get('/pvp/status', [TriviaPvpController::class, 'status'])->middleware('throttle:trivia-pvp')->name('pvp.status');
    Route::post('/pvp/queue', [TriviaPvpController::class, 'queue'])->middleware('throttle:trivia-pvp')->name('pvp.queue');
    Route::post('/pvp/challenge', [TriviaPvpController::class, 'challenge'])->middleware('throttle:trivia-pvp')->name('pvp.challenge');
    Route::post('/pvp/challenge/join', [TriviaPvpController::class, 'joinChallenge'])->middleware('throttle:trivia-pvp')->name('pvp.challenge.join');
    Route::delete('/pvp/queue', [TriviaPvpController::class, 'cancel'])->middleware('throttle:trivia-pvp')->name('pvp.cancel');

    // Reportar una pregunta jugada (respuesta incorrecta, confusa, desactualizada…).
    Route::post('/game/{gameId}/report-question', [TriviaQuestionReportController::class, 'store'])->middleware('throttle:trivia-report')->name('game.report-question');

    // Consumir un power-up durante una partida activa
    Route::post('/game/{gameId}/power-up', [TriviaPowerUpController::class, 'store'])->middleware('throttle:trivia-power-up')->name('game.power-up');

    // Habilidades de Trivia Battle (la sala debe ser 'battle' y estar activado)
    Route::post('/game/{gameId}/battle/ability', [TriviaBattleAbilityController::class, 'store'])->middleware('throttle:trivia-power-up')->name('game.battle.ability');

    // Pausar/reanudar partida manualmente (solo host o admin, ver TriviaRoomPolicy::start)
    Route::post('/game/{gameId}/pause', [TriviaPauseController::class, 'pause'])->middleware('throttle:trivia-control')->name('game.pause');
    Route::post('/game/{gameId}/resume', [TriviaPauseController::class, 'resume'])->middleware('throttle:trivia-control')->name('game.resume');
});

// Inicio manual: host jugador o administrador. La policy del controlador
// decide si el usuario autenticado puede iniciar esa sala concreta.
Route::prefix('trivia-game')->name('trivia-games.')->middleware(['auth', 'verified', 'role:player,admin,superadmin'])->group(function() {
    Route::post('/room/{id}/start', TriviaStartController::class)->middleware('throttle:trivia-control')->name('room.start');
});

// ====================================
// RUTAS PARA SIDEBAR MENÚ (NUEVAS)
// ====================================

// ── Players, admins y superadmins: lobby y sala de espera (solo observar) ─────
Route::prefix('trivia')->name('trivia.')->middleware(['auth', 'role:player,admin,superadmin'])->group(function() {
    Route::get('/lobby', [TriviaGameController::class, 'lobby'])->name('lobby');
    // El código de una sala privada es su invitación: se limitan las consultas
    // por código para que no se pueda adivinar probando.
    Route::get('/room/{code}/lobby', [TriviaGameController::class, 'waitingRoom'])->middleware('throttle:60,1')->name('room.wait');
    Route::get('/room/{code}/state', [TriviaGameController::class, 'roomState'])->middleware('throttle:120,1')->name('room.state');
    // "Tengo un código": resuelve el código a su sala (los fallos se bloquean por usuario).
    Route::post('/join-code', [TriviaGameController::class, 'joinByCode'])->middleware('throttle:20,1')->name('join-code');

    // Juego responsable: mismos límites y autoexclusión que en Bingo (un solo `player_gaming_limits` por jugador),
    // accesibles también para quien solo juega Trivia.
    Route::get('/responsible-gaming', [ResponsibleGamingController::class, 'page'])->name('responsible-gaming');
    Route::get('/responsible-gaming/data', [ResponsibleGamingController::class, 'show'])->name('responsible-gaming.data');
    Route::put('/responsible-gaming/limits', [ResponsibleGamingController::class, 'update'])->middleware('throttle:trivia-control')->name('responsible-gaming.limits');
    Route::post('/responsible-gaming/self-exclude', [ResponsibleGamingController::class, 'selfExclude'])->middleware('throttle:trivia-control')->name('responsible-gaming.self-exclude');
});

// ── Todos los usuarios autenticados: alias de compatibilidad con el sidebar ────
Route::prefix('trivia')->name('trivia.')->middleware(['auth'])->group(function() {
    // Alias para rooms (compatibility con sidebar) — redirige a ruta ya protegida por role:admin,superadmin
    Route::get('/rooms', function() {
        return redirect()->route('trivia-rooms-admin.index');
    })->name('rooms.index');

    // Alias para questions (compatibility con sidebar) — redirige a ruta ya protegida por role:admin,superadmin
    Route::get('/questions', function() {
        return redirect()->route('trivia-questions.index', ['roomId' => 'all']);
    })->name('questions.index');
});

// Leaderboard: permiso asignado a todos los roles relevantes en RolePermissionSeeder
// (admin, treasurer, commerce, subsidiary, seller, customer, player).
Route::prefix('trivia')->name('trivia.')->middleware(['auth', 'multiPermission:games.trivia.leaderboard.view'])->group(function() {
    Route::get('/leaderboard', [TriviaReportController::class, 'leaderboard'])->name('leaderboard');
    Route::get('/skill-ranking', [TriviaReportController::class, 'skillRanking'])->name('skill-ranking');
});

// Estadísticas globales (incluye total_prizes agregados — dato financiero): solo
// admin/treasurer/player tienen games.trivia.stats.view en el seeder. Antes esta
// ruta solo exigía 'auth', exponiendo montos de premios a cualquier rol autenticado
// (commerce, subsidiary, seller, customer) sin ese permiso.
Route::prefix('trivia')->name('trivia.')->middleware(['auth', 'multiPermission:games.trivia.stats.view'])->group(function() {
    Route::get('/stats', [TriviaReportController::class, 'stats'])->name('stats');
});

// Métricas de gestión (banco de preguntas, embudo, economía y disputas): muestran dinero de la
// plataforma, así que solo quien gestiona salas — los jugadores sí tienen stats.view.
Route::prefix('trivia')->name('trivia.')->middleware(['auth', 'multiPermission:games.trivia.rooms.manage'])->group(function() {
    Route::get('/metrics', [TriviaMetricsController::class, 'page'])->name('metrics');
    Route::get('/metrics/questions', [TriviaMetricsController::class, 'questions'])->name('metrics.questions');
    Route::get('/metrics/funnel', [TriviaMetricsController::class, 'funnel'])->name('metrics.funnel');
    Route::get('/metrics/economy', [TriviaMetricsController::class, 'economy'])->name('metrics.economy');
    Route::get('/metrics/disputes', [TriviaMetricsController::class, 'disputes'])->name('metrics.disputes');
    Route::get('/metrics/pvp', [TriviaMetricsController::class, 'pvp'])->name('metrics.pvp');
    Route::get('/metrics/powerups', [TriviaMetricsController::class, 'powerups'])->name('metrics.powerups');
    Route::get('/metrics/retention', [TriviaMetricsController::class, 'retention'])->name('metrics.retention');
    Route::get('/metrics/anticheat', [TriviaMetricsController::class, 'anticheat'])->name('metrics.anticheat');
    Route::get('/metrics/difficulty', [TriviaMetricsController::class, 'difficulty'])->name('metrics.difficulty');
    Route::get('/metrics/latency', [TriviaMetricsController::class, 'latency'])->name('metrics.latency');
    Route::get('/metrics/peak-hours', [TriviaMetricsController::class, 'peakHours'])->name('metrics.peak-hours');
    Route::get('/metrics/responsible-gaming', [TriviaMetricsController::class, 'responsibleGaming'])->name('metrics.responsible-gaming');
});

// ── Partidas — historial y detalle: solo player/admin/superadmin (no
// 'auth' suelto como el grupo de arriba). show() además exige haber
// participado en la partida (o ser admin/superadmin) — antes cualquier
// usuario autenticado podía ver el scoreboard y las preguntas con
// respuesta correcta de una partida ajena con solo cambiar el {id}. ──────
Route::prefix('trivia')->name('trivia.')->middleware(['auth', 'role:player,admin,superadmin'])->group(function() {
    Route::get('/games', [TriviaGamesController::class, 'index'])->name('games.index');
    Route::get('/games/{id}', [TriviaGamesController::class, 'show'])->name('games.show');
});

// ── Nuevas rutas para el juego "El Poder del Saber" ───────────────────────────
Route::prefix('trivia')->name('trivia.')->middleware(['auth', 'role:player,admin,superadmin'])->group(function() {
    // Página de juego activo
    Route::get('/play/{gameId}', [TriviaGameController::class, 'play'])->name('play');

    // Página de resultados
    Route::get('/play/{gameId}/results', [TriviaGameController::class, 'playResults'])->name('play.results');
});
