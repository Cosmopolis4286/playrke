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
        'min_players' => 1,
        // Salas con premio (garantizado, de sponsor o pozo): mínimo de jugadores (sin contar al anfitrión) para iniciar.
        'min_players_with_prize' => (int) env('TRIVIA_MIN_PLAYERS_WITH_PRIZE', 3),

        // Ciclo de cada pregunta: abierta → cerrada (revelación) → siguiente.
        // Al cerrarse se anuncia a toda la sala la respuesta correcta y cuántos
        // eligieron cada opción; la siguiente pregunta llega tras reveal_seconds.
        'reveal_seconds' => (int) env('TRIVIA_REVEAL_SECONDS', 4),
        // Segundos extra de revelación cuando la pregunta trae explicación (para leerla antes de la siguiente).
        'explanation_extra_seconds' => (int) env('TRIVIA_EXPLANATION_EXTRA_SECONDS', 4),
        // Margen tras el vencimiento antes de cerrar por tiempo: absorbe la
        // latencia de las respuestas enviadas justo en el último segundo.
        'close_grace_seconds' => (int) env('TRIVIA_CLOSE_GRACE_SECONDS', 1),

        // Los puntos de una respuesta no se configuran aquí: los fija TriviaAnswerScorer (1000 + hasta 500 por rapidez).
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
        // Salió de la pestaña en al menos esta fracción de sus preguntas Y acertó al menos esta fracción de ellas.
        'tab_away_min_share' => (float) env('TRIVIA_INTEGRITY_TAB_AWAY_SHARE', 0.6),
        'tab_away_min_accuracy' => (float) env('TRIVIA_INTEGRITY_TAB_AWAY_ACCURACY', 0.85),
    ],

    // Avisos a los admins sobre preguntas reportadas por jugadores.
    'reports' => [
        // Se avisa cuando una pregunta llega a este número de reportes sin revisar (una sola vez por tanda). 0 = nunca.
        'notify_at' => (int) env('TRIVIA_REPORTS_NOTIFY_AT', 3),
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
    | Trivia PvP (partida rápida con elección de contrincantes)
    |--------------------------------------------------------------------------
    | El jugador elige entrada y mesa (nº de jugadores); el pozo es entrada × jugadores, menos la comisión de la casa, y
    | se reparte según `payouts`. Apagado por defecto: mueve dinero real (revisar legalidad por país antes de activarlo).
    | La entrada se cobra al emparejar, no al buscar.
    */
    'pvp' => [
        'enabled' => filter_var(env('TRIVIA_PVP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Comisión de la casa sobre el pozo (%). 10 = en una mesa de 10 con entrada 5, el pozo es 50 y el ganador cobra 45.
        'rake_percent' => (float) env('TRIVIA_PVP_RAKE_PERCENT', 10),
        // Tamaños de mesa (jugadores en total, contrincantes = tamaño − 1).
        'sizes' => array_map('intval', array_filter(explode(',', (string) env('TRIVIA_PVP_SIZES', '2,3,5,10')))),
        // Entradas permitidas por moneda (ISO) en importe de esa moneda. Solo se ofrecen las monedas activas.
        'entries' => ['USD' => array_map('floatval', array_filter(explode(',', (string) env('TRIVIA_PVP_ENTRIES_USD', '1,2,5,10'))))],
        // Reparto del pozo neto por tamaño de mesa, en % por puesto (suma 100). Sin entrada para el tamaño = ganador se lleva todo.
        'payouts' => [
            2 => [100],
            3 => [100],
            5 => [100],
            10 => [100],
        ],
        'questions' => (int) env('TRIVIA_PVP_QUESTIONS', 7),
        'seconds_per_question' => (int) env('TRIVIA_PVP_SECONDS', 15),
        // Búsqueda: segundos hasta vencer el ticket (sin cobrar nada) y ventana de rating (+ ampliación cada 10 s de espera).
        'search_timeout_seconds' => (int) env('TRIVIA_PVP_SEARCH_TIMEOUT', 60),
        // Reto a amigos por código: cuánto espera la mesa a que se unan todos.
        'challenge_timeout_seconds' => (int) env('TRIVIA_PVP_CHALLENGE_TIMEOUT', 300),
        'rating_window' => (int) env('TRIVIA_PVP_RATING_WINDOW', 200),
        'rating_widen_per_10s' => (int) env('TRIVIA_PVP_RATING_WIDEN', 100),
        'default_rating' => 1000,
        // Anti-colusión: máximo de mesas que dos mismos jugadores pueden compartir en 24 h (0 = sin tope).
        'max_repeat_pairing_24h' => (int) env('TRIVIA_PVP_MAX_REPEAT_PAIRING', 3),
        // "Anfitrión" de las salas creadas por el sistema (host_id es obligatorio en la tabla).
        'system_host_id' => '0',
        // Cola de los jobs de emparejamiento.
        'queue' => env('TRIVIA_PVP_QUEUE', 'trivia') ?: null,
        // Días que se conservan los tickets cerrados (para métricas).
        'retention_days' => (int) env('TRIVIA_PVP_RETENTION_DAYS', 90),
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
];
