<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Stop (Basta / Tutti Frutti)
    |--------------------------------------------------------------------------
    | Dominio en construcción: solo reglas y motor de rondas. Sin cuotas ni
    | premios en dinero hasta resolver la revisión legal (ver docs/domains/STOP.md).
    */

    // Apagado por defecto: las rutas responden 404 hasta activarlo (STOP_ENABLED=true).
    'enabled' => (bool) env('STOP_ENABLED', false),

    // Cola de los jobs de cierre/avance de ronda (null = la por defecto).
    // Cola de los jobs de Stop (cierre y avance de rondas, aviso final del lobby). Propia por defecto: así un atraso de otros jobs
    // (mails, Bingo...) no retrasa el cierre de las rondas. Vacía = cola `default`.
    'queue' => env('STOP_QUEUE', 'stop'),

    // Palabras aprobadas que debe tener una categoría para una letra para entrar al sorteo de
    // esa ronda (evita rondas imposibles). Sin cobertura suficiente se cae al sorteo libre.
    'min_words_per_letter' => (int) env('STOP_MIN_WORDS_PER_LETTER', 2),

    // Minutos que una sala puede esperar jugadores antes de cancelarse (stop:sweep).
    'waiting_ttl_minutes' => (int) env('STOP_WAITING_TTL_MINUTES', 60),

    // Segundos desde que arranca el reloj de la ronda antes de poder pulsar ¡STOP! (frena a los bots).
    // Segundos que se comparte en caché la parte común de la revisión de una ronda (cada jugador la pide al cerrarse). 0 = sin caché.
    // Cobertura de letras del diccionario (qué categorías tienen palabras para cada letra), calculada al empezar cada ronda. 0 = sin caché.
    'letters_cache_seconds' => (int) env('STOP_LETTERS_CACHE_SECONDS', 600),
    'reveal_cache_seconds' => (int) env('STOP_REVEAL_CACHE_SECONDS', 2),

    // Un plural cuyo singular está aprobado vale como esa palabra («gatos» con «gato») y puntúa como la misma. No se aplica
    // a categorías donde el plural no tiene sentido (por slug).
    'plural_folding' => [
        'enabled' => filter_var(env('STOP_PLURAL_FOLDING', true), FILTER_VALIDATE_BOOLEAN),
        'skip_categories' => ['country', 'city', 'name', 'surname', 'brand'],
    ],

    'min_seconds_before_stop' => (int) env('STOP_MIN_SECONDS_BEFORE_STOP', 8),

    // Salas en espera que un mismo anfitrión puede tener a la vez (evita inundar el lobby).
    'max_open_rooms_per_host' => (int) env('STOP_MAX_OPEN_ROOMS_PER_HOST', 3),

    // Rondas seguidas sin ninguna respuesta de nadie tras las que la partida se cancela (0 la desactiva).
    'afk_rounds' => (int) env('STOP_AFK_ROUNDS', 2),

    // Segundos que se muestra la revisión de una ronda antes de pasar a la siguiente.
    'reveal_seconds' => (int) env('STOP_REVEAL_SECONDS', 8),

    // Segundos extra de revisión por cada jugador por encima de 4 (más respuestas que leer, votar y reportar) y tope.
    'reveal_seconds_per_player' => (float) env('STOP_REVEAL_SECONDS_PER_PLAYER', 0.5),
    'reveal_seconds_max' => (int) env('STOP_REVEAL_SECONDS_MAX', 20),

    // Milisegundos extra tras el vencimiento en los que aún se acepta una respuesta ya enviada (latencia de red). Máximo 900:
    // el cierre de la ronda se programa 1 s después del vencimiento.
    'answer_latency_grace_ms' => (int) env('STOP_ANSWER_LATENCY_GRACE_MS', 800),

    // Segundos de cuenta regresiva antes de que corra el reloj de la ronda.
    'countdown_seconds' => (int) env('STOP_COUNTDOWN_SECONDS', 3),

    // Palabras prohibidas (separadas por comas, normalizadas: minúsculas y sin tildes). Una respuesta que coincide es
    // inválida y no se muestra a los demás jugadores. Vacía por defecto: la define quien opera la plataforma.
    'blocked_words' => array_values(array_filter(array_map(
        fn ($w) => \App\Domains\Games\Stop\Services\StopWordNormalizer::normalize($w),
        explode(',', (string) env('STOP_BLOCKED_WORDS', '')),
    ))),

    // Palabra fuera del diccionario escrita por este número de jugadores distintos de la ronda: vale en esa
    // ronda (y queda en la cola de votación). 0 o 1 lo desactiva. El diccionario sembrado es corto.
    'unknown_word_consensus_min' => (int) env('STOP_UNKNOWN_WORD_CONSENSUS_MIN', 2),

    // Qué hacer con una palabra que cumple la letra pero no está en el
    // diccionario: 'pending' (queda pendiente de revisión, puntúa 0) o
    // 'accept' (se acepta). La votación de jugadores llegará en otra fase.
    'unknown_word_policy' => env('STOP_UNKNOWN_WORD_POLICY', 'pending'),

    // Invitaciones directas del anfitrión: tope por sala (anti-spam) y cuántas ve un jugador a la vez.
    // Reportes de respuestas ofensivas/spam en la revisión: tope por jugador y partida, y jugadores distintos que hacen
    // falta para que la respuesta deje de mostrarse a los demás.
    'reports' => [
        'max_per_game' => (int) env('STOP_REPORTS_MAX_PER_GAME', 10),
        'hide_threshold' => (int) env('STOP_REPORTS_HIDE_THRESHOLD', 3),
    ],

    // Lobby en tiempo real: ventana (s) en la que las entradas seguidas a una sala se juntan en un solo aviso final.
    // 0 = un aviso por entrada.
    // Avisos en vivo (¡STOP!, ronda, jugadores, lobby): por una cola propia con un solo worker para conservar el orden. `queued` = false los vuelve síncronos.
    'broadcast' => [
        'queued' => filter_var(env('STOP_BROADCAST_QUEUED', true), FILTER_VALIDATE_BOOLEAN),
        'queue' => env('STOP_BROADCAST_QUEUE', 'stop-events'),
    ],

    'lobby' => [
        // Segundos que se comparte la lista de salas entre quienes miran el lobby (0 = sin caché).
        'cache_seconds' => (int) env('STOP_LOBBY_CACHE_SECONDS', 3),
        'coalesce_seconds' => (int) env('STOP_LOBBY_COALESCE_SECONDS', 1),
    ],

    'invitations' => [
        'max_per_game' => (int) env('STOP_MAX_INVITATIONS_PER_GAME', 20),
        'max_listed' => 20,
    ],

    // Salas creadas por jugadores (no admins): solo privadas, para jugar con amigos. Admin/superadmin no se ven afectados.
    'player_rooms' => [
        'enabled' => filter_var(env('STOP_PLAYER_ROOMS', true), FILTER_VALIDATE_BOOLEAN),
        'max_players' => (int) env('STOP_PLAYER_ROOMS_MAX_PLAYERS', 12),
        // Salas en espera a la vez y creadas en 24 h.
        'max_open' => (int) env('STOP_PLAYER_ROOMS_MAX_OPEN', 1),
        'max_per_day' => (int) env('STOP_PLAYER_ROOMS_PER_DAY', 10),
        // Invitaciones nuevas que un jugador anfitrión puede enviar en 24 h (contra el acoso a desconocidos).
        'max_invitations_per_day' => (int) env('STOP_PLAYER_ROOMS_INVITES_PER_DAY', 30),
        // Antigüedad mínima de la cuenta para ser anfitrión (0 = sin mínimo).
        'min_account_age_hours' => (int) env('STOP_PLAYER_ROOMS_MIN_ACCOUNT_AGE_HOURS', 24),
    ],

    'rooms' => [
        'min_players' => 2,
        'max_players' => 50,
        'rounds' => ['min' => 1, 'max' => 10, 'default' => 5],
        'categories_per_round' => ['min' => 3, 'max' => 8, 'default' => 6],
        'round_seconds' => ['min' => 20, 'max' => 120, 'default' => 60],
        'grace_seconds' => 5,
    ],

    // Puntuación por categoría (configurable por sala).
    'scoring' => [
        'solo' => 150,
        'unique' => 100,
        'shared' => 50,
        'stop_bonus' => 25,
        'stop_penalty' => 25,
    ],

    // Moderación del diccionario: una palabra desconocida queda 'pending' y los jugadores la
    // votan tras la ronda. Se decide cuando alcanza `votes_to_decide` votos y la mitad contraria
    // o menos (p. ej. 3 a favor y ≤1 en contra). Los votos no cambian los puntos de la ronda ya
    // cerrada: sirven al diccionario de las siguientes partidas. Un admin puede decidir siempre.
    'moderation' => [
        'votes_to_decide' => (int) env('STOP_VOTES_TO_DECIDE', 3),
        // En salas pequeñas el umbral baja al número de votantes posibles (mínimo 2 votos);
        // los votos se acumulan entre partidas, así que una palabra sigue pudiendo decidirse.
        // Contra cuentas múltiples: la cuenta debe tener esta antigüedad y hay tope diario de votos.
        'min_account_age_hours' => (int) env('STOP_VOTE_MIN_ACCOUNT_AGE_HOURS', 24),
        'max_votes_per_day' => (int) env('STOP_VOTE_MAX_PER_DAY', 100),
        // Contra el relleno de la cola de moderación: palabras nuevas que una ronda puede dejar
        // pendientes y tope total de pendientes por idioma. Lo que excede sigue sin puntos
        // (en revisión) pero no entra a la cola.
        'max_new_words_per_round' => (int) env('STOP_MAX_NEW_WORDS_PER_ROUND', 8),
        'max_pending_words' => (int) env('STOP_MAX_PENDING_WORDS', 500),
    ],

    // Salud (stop:health, cada 5 min): umbrales de alerta.
    'health' => [
        // Segundos de retraso tras el vencimiento antes de dar una ronda o partida por atascada.
        'stuck_seconds' => (int) env('STOP_HEALTH_STUCK_SECONDS', 45),
        // p95 (s) aceptable entre el vencimiento de una ronda y su cierre real.
        'close_latency_p95_seconds' => (int) env('STOP_HEALTH_CLOSE_P95_SECONDS', 10),
        // Jobs pendientes en la cola de Stop a partir de los cuales se alerta.
        'queue_backlog' => (int) env('STOP_HEALTH_QUEUE_BACKLOG', 50),
    ],

    // Modo espectador: cualquiera con sesión puede mirar (solo mirar) una partida de una sala PÚBLICA en curso. Ve lo mismo que
    // un jugador: nunca las respuestas de una ronda abierta. Una sala privada no se puede mirar.
    'spectate' => [
        'enabled' => filter_var(env('STOP_SPECTATE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Tras terminar, la partida sigue siendo visible este tiempo (para ver el resultado final) y luego deja de serlo.
        'finished_minutes' => (int) env('STOP_SPECTATE_FINISHED_MINUTES', 15),
        // Partidas en curso que ofrece el lobby.
        'listed' => (int) env('STOP_SPECTATE_LISTED', 12),
    ],

    // Modo práctica: un humano contra bots. No cuenta para estadísticas, ranking ni señales anti-trampa.
    'practice' => [
        'enabled' => filter_var(env('STOP_PRACTICE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'max_bots' => (int) env('STOP_PRACTICE_MAX_BOTS', 4),
        // Cada nivel: probabilidad de que el bot conozca una palabra de la categoría, segundos que tarda en responder
        // desde el inicio de la ronda y probabilidad de que pulse ¡STOP! al terminar (si le sale una palabra por casilla).
        'levels' => [
            'easy' => ['know' => 0.5, 'think' => [22, 45], 'stop' => 0.0],
            'normal' => ['know' => 0.75, 'think' => [12, 30], 'stop' => 0.35],
            'hard' => ['know' => 0.92, 'think' => [6, 16], 'stop' => 0.8],
        ],
        'bot_names' => ['Bot Ana', 'Bot Luis', 'Bot Mía', 'Bot Leo', 'Bot Sol'],
    ],

    // Señales de posible trampa (StopIntegrityService): indicios para revisar con `stop:signals`; nunca sancionan.
    'integrity' => [
        'enabled' => filter_var(env('STOP_INTEGRITY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Completar todas las casillas en menos de estos segundos desde el inicio de la ronda no es humano...
        'instant_seconds' => (float) env('STOP_INTEGRITY_INSTANT_SECONDS', 3),
        // ...y solo cuenta en rondas con al menos estas categorías, repetido en al menos estas rondas de la partida.
        'instant_min_categories' => (int) env('STOP_INTEGRITY_INSTANT_MIN_CATEGORIES', 3),
        'instant_min_rounds' => (int) env('STOP_INTEGRITY_INSTANT_MIN_ROUNDS', 2),
        // Palabras que solo dos jugadores (de 3 o más) escribieron, para marcar la pareja.
        'shared_min' => (int) env('STOP_INTEGRITY_SHARED_MIN', 4),
    ],

    // Estadísticas y ranking por jugador (tabla stop_player_stats, se conserva aunque la retención borre las partidas).
    'stats' => [
        // Partidas jugadas mínimas para aparecer en el ranking: evita que quien jugó una sola vez y ganó quede primero.
        'min_games_for_ranking' => (int) env('STOP_RANKING_MIN_GAMES', 3),
        'leaderboard_size' => (int) env('STOP_LEADERBOARD_SIZE', 20),
        'cache_seconds' => (int) env('STOP_LEADERBOARD_CACHE_SECONDS', 60),
    ],

    // XP, misiones diarias y logros al terminar una partida (GameCompletionService, el mismo punto que Bingo y Trivia).
    // Mismas cantidades que los demás juegos (game_played / game_won). Contra el abuso (salas privadas con cuentas propias):
    // la práctica no da nada, hacen falta 2+ jugadores que llegaron al final, el jugador debe haber participado de verdad
    // y hay un tope diario de partidas con recompensa.
    'rewards' => [
        'enabled' => filter_var(env('STOP_REWARDS', true), FILTER_VALIDATE_BOOLEAN),
        // Jugadores humanos que llegaron al final (no abandonaron) para que la partida dé recompensas.
        'min_players' => (int) env('STOP_REWARDS_MIN_PLAYERS', 2),
        // Rondas distintas en las que el jugador escribió algo: al menos esto y la mitad de las jugadas.
        'min_rounds_answered' => (int) env('STOP_REWARDS_MIN_ROUNDS', 2),
        // Partidas con recompensa por jugador y día (0 = sin tope).
        'max_games_per_day' => (int) env('STOP_REWARDS_MAX_PER_DAY', 5),
    ],

    // Retención (stop:prune, diario): salas terminadas o canceladas y palabras pendientes sin votos.
    'retention' => [
        'games_days' => (int) env('STOP_RETENTION_GAMES_DAYS', 90),
        'pending_words_days' => (int) env('STOP_RETENTION_PENDING_WORDS_DAYS', 60),
        'chunk' => (int) env('STOP_RETENTION_CHUNK', 500),
    ],

    // Idiomas con diccionario sembrado. Una sala juega en un solo idioma: ese idioma
    // decide el diccionario que valida y las letras que salen. Un idioma solo debe estar
    // en STOP_LOCALES si su diccionario está sembrado (StopDictionarySeeder).
    'locales' => array_values(array_filter(array_map('trim', explode(',', (string) env('STOP_LOCALES', 'en,es'))))),
    'default_locale' => 'en',

    // Letras por idioma; la Ñ solo existe en español.
    'letters' => [
        'en' => [
            'classic' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'L', 'M', 'N', 'O', 'P', 'R', 'S', 'T', 'U', 'V'],
            'hard' => ['K', 'Q', 'W', 'X', 'Y', 'Z'],
        ],
        'es' => [
            'classic' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'L', 'M', 'N', 'O', 'P', 'R', 'S', 'T', 'U', 'V'],
            'hard' => ['K', 'Ñ', 'Q', 'W', 'X', 'Y', 'Z'],
        ],
    ],
];
