<?php

return [
    /*
    | Broadcast de NotificationCreated a la cola: antes iba en la petición (ShouldBroadcastNow) y, con Reverb caído,
    | lanzaba excepción justo después de guardar la fila (rompía el flujo que notificaba). false = síncrono.
    */
    'broadcast' => [
        'queued' => (bool) env('NOTIFICATIONS_BROADCAST_QUEUED', true),
        'queue' => env('NOTIFICATIONS_BROADCAST_QUEUE', 'notifications'),
    ],

    /*
    | Retención (notifications:prune, diario): leídas y NO leídas (las alertas que nadie marca como leídas crecían sin
    | límite).
    */
    'prune' => [
        'read_days' => (int) env('NOTIFICATIONS_PRUNE_READ_DAYS', 90),
        'unread_days' => (int) env('NOTIFICATIONS_PRUNE_UNREAD_DAYS', 180),
    ],

    // Tipos que el jugador puede silenciar. El resto (dinero, sistema, inscripciones) siempre se entrega.
    'mutable_types' => [
        'PROMOTION',
        'EXCHANGE_RATE',
        'LEVEL_UP',
        'ACHIEVEMENT_UNLOCKED',
        'MISSION_COMPLETED',
        'STOP_INVITATION',
        'BINGO_STARTING_SOON',
        'STOP_INVITATION_DECLINED',
        'TRIVIA_QUESTION_REPORTED', // aviso a admins: pueden silenciarlo si les resulta ruidoso
    ],

    'page_size' => 20,
];
