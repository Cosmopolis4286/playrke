<?php

/*
 * Búsqueda y filtros de listados: largo del término, tope de página, frecuencia y umbral de «búsqueda lenta».
 * Ver docs/operations/BUSQUEDA_Y_FILTROS.md.
 */
return [
    'min_length' => 2,
    'max_length' => 100,

    // Búsquedas de administración: false = por prefijo de palabra (usa índices, ~2 ms); true = «contiene» en nombres y
    // referencias (escanea la tabla: ~200 ms con 200 000 usuarios).
    'contains' => (bool) env('SEARCH_CONTAINS', false),

    'max_per_page' => 100,

    // Listados y búsquedas por persona (GET con ?search o rutas fetch-list).
    'per_minute' => (int) env('SEARCH_PER_MINUTE', 120),

    // Una consulta con LIKE que tarda más de esto cuenta como búsqueda lenta (0 = sin vigilancia).
    'slow_ms' => (int) env('SEARCH_SLOW_MS', 300),

    'overview_cache_seconds' => 120,
    'overview_days' => 14,
];
