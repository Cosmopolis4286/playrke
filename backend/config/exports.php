<?php

/*
 * Exportaciones (CSV y PDF): límites, registro y entrega diferida.
 * Todo export pasa por App\Support\Exports\CsvExport (ver docs/operations/EXPORTACIONES.md).
 */
return [
    // Frecuencia por usuario (todos los exports comparten el contador).
    'per_minute' => (int) env('EXPORTS_PER_MINUTE', 5),
    'per_hour' => (int) env('EXPORTS_PER_HOUR', 40),

    // Tope de filas de un CSV generado en la petición; al llegar se corta y se avisa en la última línea.
    'max_rows' => (int) env('EXPORTS_MAX_ROWS', 100000),

    // Por encima de estas filas, los exports con entrega diferida (movimientos de billetera) se generan en cola.
    'sync_max_rows' => (int) env('EXPORTS_SYNC_MAX_ROWS', 20000),
    // Tope del CSV generado en cola.
    'queued_max_rows' => (int) env('EXPORTS_QUEUED_MAX_ROWS', 1000000),
    'download_minutes' => (int) env('EXPORTS_DOWNLOAD_MINUTES', 60 * 24),
    'queue' => env('EXPORTS_QUEUE', 'default'),

    // Retención: registro (quién exportó qué) y archivos generados en cola.
    'log_days' => (int) env('EXPORTS_LOG_DAYS', 365),
    'files_hours' => (int) env('EXPORTS_FILES_HOURS', 48),

    'overview_cache_seconds' => 60,
    'recent' => 50,
];
