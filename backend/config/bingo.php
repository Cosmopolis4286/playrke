<?php

return [
    /*
     * Avisos de apoyo (bote/jugadores de la sala, lobby, reloj, ventas, reacciones): por una cola propia con un solo
     * worker (queue-bingo-events) para conservar el orden. `queued` = false los vuelve síncronos, como antes.
     * Los avisos del sorteo (ficha, ganador, fin) NO pasan por aquí: salen en el acto desde el worker del sorteo.
     */
    'broadcast' => [
        'queued' => filter_var(env('BINGO_BROADCAST_QUEUED', true), FILTER_VALIDATE_BOOLEAN),
        'queue' => env('BINGO_BROADCAST_QUEUE', 'bingo-events'),
    ],

    /* Reacciones: tope de avisos por segundo y sala (el resto se descarta sin error; son solo adorno visual). 0 = sin tope. */
    'reactions_max_per_second' => (int) env('BINGO_REACTIONS_MAX_PER_SECOND', 20),

    /* Segundos que se comparte la ronda activa entre las llamadas de resincronización (draw-state). 0 = sin caché. */
    'draw_state_round_cache_seconds' => (int) env('BINGO_DRAW_STATE_ROUND_CACHE_SECONDS', 2),

    /*
     * Pausa (segundos) entre el fin de una ronda y el inicio de la siguiente en
     * salas de varias rondas: los jugadores ven el resultado y una cuenta
     * regresiva antes de que empiecen las fichas de la ronda nueva.
     */
    'round_pause_seconds' => (int) env('BINGO_ROUND_PAUSE_SECONDS', 30),

    /*
     * Juego responsable (Bingo y Trivia): segundos que una compra/inscripción espera a que termine otro gasto del
     * mismo jugador antes de rechazarse con 409. El candado serializa la comprobación del límite y el cobro.
     */
    'responsible_gaming_lock_wait_seconds' => (int) env('BINGO_RG_LOCK_WAIT_SECONDS', 10),

    /*
     * Solo APP_ENV=local: segundos entre fichas cuando la sala no define
     * time_chip (0 = sin pausa). Antes se leía con env() desde el servicio,
     * que no funciona con la configuración cacheada.
     */
    /*
     * Tope de dinero "sin confirmar" por vendedor (USD): suma de sus ventas a
     * compradores externos con pago PENDING. Al superarlo no puede registrar más
     * ventas hasta que el comercio revise la cola. 0 = sin tope.
     */
    'seller_max_unreviewed_usd' => (float) env('BINGO_SELLER_MAX_UNREVIEWED_USD', 0),

    /* Horas que un pago puede seguir PENDING antes de escalarlo a conciliación. */
    'stale_payment_hours' => (int) env('BINGO_STALE_PAYMENT_HOURS', 6),

    /*
     * Días que el enlace de un jugador externo sigue vivo tras terminar o
     * cancelarse su sala (para ver resultados y el estado de su premio). Pasado
     * ese plazo el enlace expira (410), salvo que tenga un premio sin resolver.
     * 0 = nunca expira.
     */
    'external_link_grace_days' => (int) env('BINGO_EXTERNAL_LINK_GRACE_DAYS', 7),

    /*
     * Bingo en vivo (draw_pacing = HOST): el presentador pide cada bola.
     *  - host_min_gap_seconds: mínimo entre bola y bola (un doble clic no canta dos).
     *  - host_idle_auto_seconds: si el presentador no da bola ni pausa en este
     *    tiempo, el servidor sortea solo para no dejar la sala colgada. 0 (por
     *    defecto) = esperar indefinidamente: con bolas sorteadas a mano (bolillero
     *    físico) que el sistema cante por su cuenta contradiría lo que se ve en
     *    cámara; una sala abandonada se anula/cancela desde administración.
     */
    /*
     * Segundos de retraso sobre la hora de inicio tras los cuales una sala sin primera ficha dispara
     * un aviso a los superadmins (0 = sin aviso). Señal típica: más salas simultáneas que workers.
     */
    'start_delay_alert_seconds' => (int) env('BINGO_START_DELAY_ALERT_SECONDS', 90),

    /* Réplicas del worker 'bingo-draw' (mismo valor que BINGO_DRAW_WORKERS del compose); solo informativo en los avisos. */
    /*
     * 'worker' (por defecto): un sorteo ocupa un worker de la cola bingo-draw de principio a fin.
     * 'stepped': cada ficha es un paso corto y el job se re-encola con el intervalo; un worker atiende muchas salas
     * a la vez (más consultas por ficha). Las salas con presentador en vivo siguen en modo 'worker'.
     */
    'draw_mode' => env('BINGO_DRAW_MODE', 'worker'),

    'draw_workers' => (int) env('BINGO_DRAW_WORKERS', 3),

    /* Idempotencia de la venta del punto de venta: una reserva PROCESSING más vieja que esto se considera abandonada. */
    'sale_idempotency_stale_seconds' => (int) env('BINGO_SALE_IDEMPOTENCY_STALE_SECONDS', 60),
    'sale_idempotency_keep_days' => (int) env('BINGO_SALE_IDEMPOTENCY_KEEP_DAYS', 2),

    /* Segundos de retraso de inicio a partir de los cuales se deja un error en el log (Sentry/Slack/Telegram). */
    'start_delay_alert_seconds' => (int) env('BINGO_START_DELAY_ALERT_SECONDS', 30),

    /* Aviso a quien tiene cartones: minutos antes del inicio (0 = apagado). */
    'start_reminder_minutes' => (int) env('BINGO_START_REMINDER_MINUTES', 10),

    /* Máximo de jugadores que viajan en el evento PlayersProgress y en el resync (los más cercanos a ganar). */
    'players_progress_limit' => (int) env('BINGO_PLAYERS_PROGRESS_LIMIT', 20),

    'host_min_gap_seconds' => (int) env('BINGO_HOST_MIN_GAP_SECONDS', 2),
    'host_idle_auto_seconds' => (int) env('BINGO_HOST_IDLE_AUTO_SECONDS', 0),

    /*
     * Cartón especial (dorado): recargo sobre el precio base del cartón, en %.
     * No cambia las probabilidades ni los premios: es un extra de presentación
     * y utilidades (resaltado, radar de números). El recargo entra a la venta
     * y se reparte con las mismas comisiones y pozo que el resto de la venta.
     */
    'special_card_surcharge_pct' => (float) env('BINGO_SPECIAL_CARD_SURCHARGE_PCT', 25),

    'dev_chip_interval_seconds' => (int) env('BINGO_DEV_INTERVAL_SECONDS', 3),
];
