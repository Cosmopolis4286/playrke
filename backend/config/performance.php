<?php

/*
 * Caché y rendimiento: TTL de los datos que se calculan en cada página, muestreo de aciertos de caché y
 * umbrales de la vista Negocio › Rendimiento. Ver docs/operations/CACHE_Y_RENDIMIENTO.md.
 */
return [
    // Insignias del menú (pendientes de billetera, Bingo, USDT, Stop). 0 = sin caché.
    'badge_cache_seconds' => (int) env('PERF_BADGE_CACHE_SECONDS', 10),

    // Fuentes externas (tasas): tras un fallo no se vuelve a llamar durante este tiempo y se sirve el último valor bueno.
    'external_fail_backoff_seconds' => (int) env('PERF_EXTERNAL_FAIL_BACKOFF', 30),
    'external_stale_seconds' => (int) env('PERF_EXTERNAL_STALE_SECONDS', 21600),

    // Rol activo por petición: se calcula una vez (antes 5 veces por página). Se apaga en las pruebas.
    'memoize_roles' => (bool) env('PERF_MEMOIZE_ROLES', true),

    // Aciertos/fallos de caché: se cuenta 1 de cada N operaciones (0 = apagado) para no duplicar el tráfico a Redis.
    'cache_sample_every' => (int) env('PERF_CACHE_SAMPLE_EVERY', 20),

    // Avisos de la vista de rendimiento.
    'redis_memory_warn_percent' => 70,
    'overview_cache_seconds' => 30,
    'overview_days' => 14,
];
