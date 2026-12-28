<?php

/**
 * Configuración del módulo Trivia.
 */

return [
    // Cola de los jobs del ciclo de pregunta (cierre por tiempo y avance). Por defecto `trivia`: una cola propia evita
    // que un atraso de otros jobs retrase las preguntas; la atiende el worker `queue-trivia` (y, de respaldo, el general).
    // `TRIVIA_QUEUE=` (vacío) la manda a la cola por defecto. Es `trivia.queue` (antes estaba dentro de `game` y nunca se leía).
    'queue' => env('TRIVIA_QUEUE', 'trivia') ?: null,

    /*
    |--------------------------------------------------------------------------
    | Configuraciones de Juego
    |--------------------------------------------------------------------------
    */
    'game' => [
        'default_question_count' => 10,
        'default_time_per_question' => 15, // segundos
        'min_players' => 1,
        // Salas con premio (garantizado, de sponsor o pozo): mínimo de jugadores (sin contar al anfitrión) para iniciar.
        'min_players_with_prize' => (int) env('TRIVIA_MIN_PLAYERS_WITH_PRIZE', 3),
        'max_players' => 1000,
        'max_response_time' => 30, // segundos

        // Ciclo de cada pregunta: abierta → cerrada (revelación) → siguiente.
        // Al cerrarse se anuncia a toda la sala la respuesta correcta y cuántos
        // eligieron cada opción; la siguiente pregunta llega tras reveal_seconds.
        'reveal_seconds' => (int) env('TRIVIA_REVEAL_SECONDS', 4),
        // Margen tras el vencimiento antes de cerrar por tiempo: absorbe la
        // latencia de las respuestas enviadas justo en el último segundo.
        // Segundos extra de revelación cuando la pregunta trae explicación (para leerla antes de la siguiente).
        'explanation_extra_seconds' => (int) env('TRIVIA_EXPLANATION_EXTRA_SECONDS', 4),
        'close_grace_seconds' => (int) env('TRIVIA_CLOSE_GRACE_SECONDS', 1),

        // Puntuación
        'base_points_per_question' => 100,
        'time_bonus_multiplier' => 0.5, // 50% extra por rapidez
        'streak_bonus' => [ // Puntos extra por racha
            'enabled' => true,
            'multiplier' => 0.1, // 10% extra por cada respuesta correcta consecutiva
            'max_multiplier' => 2.0, // Máximo 2x
        ],
    ],

    // Sala de espera: ventana (s) en la que las entradas seguidas se juntan en un solo aviso a la sala. 0 = un aviso por entrada.
    'room' => [
        'join_coalesce_seconds' => (int) env('TRIVIA_JOIN_COALESCE_SECONDS', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | Trivia Battle
    |--------------------------------------------------------------------------
    | Apagado por defecto: mientras no esté el motor de habilidades, una sala
    | 'battle' se jugaría como Trivia clásica con otra etiqueta.
    */
    'battle' => [
        'enabled' => (bool) env('TRIVIA_BATTLE_ENABLED', false),
    ],

    // Avisos del ciclo de la partida (pregunta enviada/cerrada, inicio, pausa, final): se publican desde una cola propia con un
    // solo worker para que el ciclo no espere a Reverb y un fallo se reintente. `queued` = false los vuelve síncronos.
    'broadcast' => [
        'queued' => filter_var(env('TRIVIA_BROADCAST_QUEUED', true), FILTER_VALIDATE_BOOLEAN),
        'queue' => env('TRIVIA_BROADCAST_QUEUE', 'trivia-events'),
    ],

    // Retención: pasados estos días desde que terminó una partida se borran sus respuestas, usos de poderes y eventos
    // (el puntaje, los participantes y las preguntas de la partida se conservan). 0 = no borrar nada.
    'retention' => [
        'answers_days' => (int) env('TRIVIA_RETENTION_ANSWERS_DAYS', 180),
        'chunk' => (int) env('TRIVIA_RETENTION_CHUNK', 50),
    ],

    // Señales de posible trampa (TriviaIntegrityService): indicios para revisar con `trivia:signals`; nunca sancionan.
    'integrity' => [
        'enabled' => filter_var(env('TRIVIA_INTEGRITY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Respuestas válidas mínimas del jugador para evaluar sus tiempos.
        'min_answers' => (int) env('TRIVIA_INTEGRITY_MIN_ANSWERS', 8),
        // Desviación típica (ms) de sus tiempos por debajo de la cual no parece una persona.
        'uniform_stddev_ms' => (int) env('TRIVIA_INTEGRITY_UNIFORM_STDDEV_MS', 120),
        // Todas correctas con un tiempo medio (ms) menor a este: más rápido que leer la pregunta.
        'fast_perfect_mean_ms' => (int) env('TRIVIA_INTEGRITY_FAST_PERFECT_MS', 1500),
        // Preguntas en las que dos jugadores (de 3 o más) eligieron la misma opción incorrecta que nadie más eligió.
        'shared_wrong_min' => (int) env('TRIVIA_INTEGRITY_SHARED_WRONG_MIN', 3),
    ],

    // Reto diario: mismas preguntas para todos ese día, en solitario y sin dinero. Un intento por jugador y día.
    'daily' => [
        'enabled' => filter_var(env('TRIVIA_DAILY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'questions' => (int) env('TRIVIA_DAILY_QUESTIONS', 5),
        'seconds_per_question' => (int) env('TRIVIA_DAILY_SECONDS', 15),
        // Margen (ms) tras el plazo que absorbe la latencia de la respuesta enviada en el último instante.
        'grace_ms' => (int) env('TRIVIA_DAILY_GRACE_MS', 1500),
        // No repetir preguntas de los últimos N retos mientras el banco alcance.
        'no_repeat_days' => (int) env('TRIVIA_DAILY_NO_REPEAT_DAYS', 14),
        'ranking_size' => 20,
    ],

    // Práctica contra bots: en solitario, sin dinero ni estadísticas. Los bots los simula el servidor.
    'practice' => [
        'enabled' => filter_var(env('TRIVIA_PRACTICE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'questions' => (int) env('TRIVIA_PRACTICE_QUESTIONS', 7),
        'seconds_per_question' => (int) env('TRIVIA_PRACTICE_SECONDS', 15),
        'grace_ms' => (int) env('TRIVIA_PRACTICE_GRACE_MS', 1500),
        // Partidas de práctica que se pueden empezar por día (evita usarlo para vaciar el banco de preguntas).
        'max_per_day' => (int) env('TRIVIA_PRACTICE_MAX_PER_DAY', 30),
        // No repetir las preguntas de las últimas N partidas del jugador mientras el banco alcance.
        'no_repeat_runs' => 3,
        // Por nivel: acierto base de los bots y fracción del tiempo que tardan en responder.
        'levels' => [
            'easy' => ['accuracy' => 0.5, 'speed' => 0.55],
            'medium' => ['accuracy' => 0.7, 'speed' => 0.4],
            'hard' => ['accuracy' => 0.88, 'speed' => 0.28],
        ],
    ],

    // Reintento de premios sin pagar: solo se revisan las partidas terminadas en esta ventana (revisar toda la historia
    // cada 5 minutos crece sin límite). Un premio sin resolver pasada la ventana se atiende a mano desde el panel.
    'prizes' => [
        'retry_window_days' => (int) env('TRIVIA_PRIZE_RETRY_DAYS', 14),
    ],

    // Segundos que se comparten en caché los reportes globales (ranking y estadísticas: recorren todas las partidas). 0 = sin caché.
    'reports' => [
        'cache_seconds' => (int) env('TRIVIA_REPORTS_CACHE_SECONDS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Configuraciones de Redis
    |--------------------------------------------------------------------------
    */
    'redis' => [
        'prefix' => 'trivia:',
        'ttl' => [
            'game_state' => 3600, // 1 hora
            'room' => 7200, // 2 horas
            'score' => 3600,
            'leaderboard' => 3600,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Timeout de sesión Postgres (conexiones 'pgsql'/'pgsql_trivia')
    |--------------------------------------------------------------------------
    |
    | PDO_pgsql no acota queries en ejecución ni conexiones ESTABLISHED cuyo
    | socket dejó de responder (PDO::ATTR_TIMEOUT solo limita el connect()
    | inicial) — sin este límite, un socket "zombie" (ej. tras reiniciar los
    | contenedores Docker con un test en curso) bloquea el proceso PHP en
    | poll() indefinidamente. Ver TriviaServiceProvider::guardPgsqlTriviaAgainstHungQueries().
    */
    'pgsql_statement_timeout_ms' => env('DB_PGSQL_STATEMENT_TIMEOUT_MS', 15000),

    /*
    |--------------------------------------------------------------------------
    | Configuraciones de WebSocket
    |--------------------------------------------------------------------------
    */
    'websocket' => [
        'channels' => [
            'room' => 'trivia.room.{roomId}',
            'game' => 'trivia.game.{gameId}',
            'player' => 'trivia.player.{playerId}',
        ],
        'events' => [
            'game_started' => 'trivia.game.started',
            'question_sent' => 'trivia.question.sent',
            'answer_submitted' => 'trivia.answer.submitted',
            'score_updated' => 'trivia.score.updated',
            'game_finished' => 'trivia.game.finished',
            'player_joined' => 'trivia.player.joined',
            'player_left' => 'trivia.player.left',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Configuraciones de Rate Limiting
    |--------------------------------------------------------------------------
    */
    'rate_limits' => [
        'submit_answer' => [
            'max_attempts' => 60,
            'decay_minutes' => 1,
        ],
        'join_room' => [
            'max_attempts' => 10,
            'decay_minutes' => 1,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Configuraciones de Microservicios
    |--------------------------------------------------------------------------
    |
    | Preparación para extracción a microservicios.
    | Cuando se migre, estos endpoints se usarán para comunicación
    | entre servicios.
    |
    */
    'microservice' => [
        'enabled' => false,
        'base_url' => env('TRIVIA_SERVICE_URL', 'http://localhost:3000'),
        'api_key' => env('TRIVIA_SERVICE_API_KEY'),
        'timeout' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature Flags
    |--------------------------------------------------------------------------
    |
    | 'chat' y 'spectator_mode' se retiraron el 2026-08-31 — no tenían
    | ningún código consumidor ni especificación de reglas de negocio (ver
    | CHANGELOG_AUDIT_2026_08.md en app/Domains/Games/Trivia/). Revisitar si
    | hay un diseño concreto que implementar.
    */
    'features' => [
        // Power-ups implementados (fifty_fifty, double_points, skip,
        // extra_time) — pero el on/off real es por sala, vía
        // TriviaRoom.settings.allow_powerups, no este flag global.
        'powerups' => false,
        'anonymous_play' => true, // Permitir juego sin login
    ],
];
