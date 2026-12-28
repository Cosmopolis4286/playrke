<?php

return [
    /*
    | Claves VAPID del servidor. Se generan una vez con `php artisan push:vapid` y se guardan SOLO en el .env.prod del
    | servidor (nunca en el repositorio ni por chat). Sin ellas el push queda desactivado y la interfaz lo oculta.
    */
    'public_key' => env('VAPID_PUBLIC_KEY'),
    'private_key' => env('VAPID_PRIVATE_KEY'),

    /* Contacto que se presenta al servicio push: «mailto:soporte@dominio» o la URL https de la aplicación. */
    'subject' => env('VAPID_SUBJECT', env('APP_URL', 'http://localhost')),

    /* Tipos de notificación que también salen por push (mismos que Telegram: sin saldos ni datos sensibles). */
    'notify_types' => ['TRIVIA_STARTING_SOON', 'BINGO_STARTING_SOON', 'TRIVIA_REGISTRATION', 'BINGO_SALE_PAYMENT_REVIEWED'],

    /*
     * El servidor hace una petición POST al endpoint que registra el navegador: solo se aceptan los servicios push
     * conocidos (sufijos de dominio, siempre https en el puerto 443). Evita que un usuario registre una dirección
     * interna y use al servidor como proxy (SSRF).
     */
    'allowed_hosts' => [
        'fcm.googleapis.com',
        'push.services.mozilla.com',
        'push.apple.com',
        'notify.windows.com',
    ],

    'max_devices_per_user' => 5,

    /* Fallos seguidos tras los que se elimina una suscripción que no responde. */
    'max_failures' => 5,

    'ttl_seconds' => 3600,
];
