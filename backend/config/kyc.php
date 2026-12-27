<?php

return [
    /*
    | Envíos de documentos por jugador y día (cada envío son hasta 3 archivos de 10 MB). 0 = sin tope.
    */
    'max_submissions_per_day' => (int) env('KYC_MAX_SUBMISSIONS_PER_DAY', 5),

    /*
    | Retención (kyc:prune, diario). Los archivos de documentos RECHAZADOS se borran pasados N días (la fila queda como
    | historial, sin archivos). Los APROBADOS no se borran salvo que se indique un plazo: depende de la normativa de cada
    | país (decisión legal). Los huérfanos (sin fila: usuario eliminado o solicitud reemplazada) se borran siempre.
    */
    'retention' => [
        'rejected_days' => (int) env('KYC_RETENTION_REJECTED_DAYS', 180),
        'approved_days' => env('KYC_RETENTION_APPROVED_DAYS') !== null && env('KYC_RETENTION_APPROVED_DAYS') !== '' ? (int) env('KYC_RETENTION_APPROVED_DAYS') : null,
        'access_log_days' => (int) env('KYC_ACCESS_LOG_DAYS', 730),
    ],

    // Estadísticas del panel (segundos de caché; se invalidan al resolver o enviar un documento). 0 = sin caché.
    'stats_cache_seconds' => (int) env('KYC_STATS_CACHE_SECONDS', 30),
];
