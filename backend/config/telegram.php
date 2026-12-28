<?php

return [
    // Token del bot (BotFather). Solo en el entorno del servidor, nunca en el repositorio.
    'bot_token' => env('TELEGRAM_BOT_TOKEN'),
    // @usuario del bot sin la arroba; se usa para armar el enlace de vinculación t.me/<bot>?start=<código>.
    'bot_username' => env('TELEGRAM_BOT_USERNAME'),
    // Secreto que Telegram devuelve en la cabecera X-Telegram-Bot-Api-Secret-Token de cada webhook.
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

    // Minutos de vigencia del código de vinculación.
    'link_code_ttl_minutes' => 10,
    // Con cuántos minutos de anticipación se avisa que una sala de Trivia programada va a empezar.
    'starting_soon_minutes' => 10,

    // Solo estos tipos de notificación salen por Telegram (nada con saldos ni datos sensibles).
    'notify_types' => ['TRIVIA_STARTING_SOON', 'BINGO_STARTING_SOON', 'TRIVIA_REGISTRATION', 'BINGO_SALE_PAYMENT_REVIEWED'],
];
