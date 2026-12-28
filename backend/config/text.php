<?php

/*
 * Texto libre: límites comunes y parámetros de la vista de métricas.
 * Las validaciones concretas siguen en cada FormRequest; estos valores son la
 * referencia (y el tope) para lo que no pasa por un formulario, como el
 * contenido que se guarda dentro de `data` de las notificaciones.
 */
return [
    'max' => [
        'username' => 30,
        'person_name' => 100,
        'title' => 255,
        'description' => 1000,
        'note' => 500,
        'reason' => 500,
        'bio' => 500,
        'live_message' => 140,
    ],

    // Tope de cada texto guardado dentro de notifications.data (y de sus elementos anidados).
    'notification_data_string_max' => 500,

    'overview_cache_seconds' => 300,
    'overview_days' => 14,
    'sample_size' => 20,
];
