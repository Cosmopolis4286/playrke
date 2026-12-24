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
    'queue' => env('STOP_QUEUE'),

    // Segundos que se muestra la revisión de una ronda antes de pasar a la siguiente.
    'reveal_seconds' => (int) env('STOP_REVEAL_SECONDS', 8),

    // Segundos de cuenta regresiva antes de que corra el reloj de la ronda.
    'countdown_seconds' => (int) env('STOP_COUNTDOWN_SECONDS', 3),

    // Qué hacer con una palabra que cumple la letra pero no está en el
    // diccionario: 'pending' (queda pendiente de revisión, puntúa 0) o
    // 'accept' (se acepta). La votación de jugadores llegará en otra fase.
    'unknown_word_policy' => env('STOP_UNKNOWN_WORD_POLICY', 'pending'),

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

    // El diccionario base es en inglés: sin Ñ. Cuando haya diccionario en español, se añade.
    'letters' => [
        'classic' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'L', 'M', 'N', 'O', 'P', 'R', 'S', 'T', 'U', 'V'],
        'hard' => ['K', 'Q', 'W', 'X', 'Y', 'Z'],
    ],
];
