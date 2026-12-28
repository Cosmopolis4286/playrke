<?php

return [
    /** Días que se conserva el registro de entregas (delivery_logs). */
    'log_days' => (int) env('DELIVERY_LOG_DAYS', 90),

    /** Días que se conservan los jobs fallidos (failed_jobs) antes de podarlos. */
    'failed_jobs_days' => (int) env('DELIVERY_FAILED_JOBS_DAYS', 14),

    /** Si hay más jobs fallidos que esto, delivery:prune lo registra como crítico (queda en /logs y dispara la alerta). */
    'failed_jobs_alert' => (int) env('DELIVERY_FAILED_JOBS_ALERT', 20),

    /** Días que se conservan los CSV generados para el correo semanal (storage/app/reports). */
    'reports_days' => (int) env('DELIVERY_REPORTS_DAYS', 30),

    'overview_cache_seconds' => 60,
];
