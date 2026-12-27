<?php

return [
    /*
     * Latido de los workers de cola: cada worker escribe un archivo local que el healthcheck de Docker lee
     * (`php artisan ops:health worker`). Solo se activa en los contenedores de workers (docker-compose.prod.yml);
     * en local y en tests no escribe nada.
     */
    'worker_health' => (bool) env('WORKER_HEALTH_ENABLED', false),

    /*
     * Instrumentación de base de datos (App\Support\Ops\QueryMonitor). Registra el SQL (sin valores) y el origen.
     *  - slow_query_ms: consultas que tardan al menos esto se escriben como [db] Consulta lenta. 0 = apagado.
     *  - max_queries_per_unit: una petición HTTP / job / comando con más consultas que esto deja un aviso. 0 = apagado.
     *  - lazy_loading: 'log' avisa de cargas perezosas (N+1) en vez de lanzar excepción; 'off' = apagado.
     */
    'slow_query_ms' => (float) env('DB_SLOW_QUERY_MS', 500),
    'max_queries_per_unit' => (int) env('DB_MAX_QUERIES_PER_UNIT', 150),
    'lazy_loading' => env('DB_LAZY_LOADING_MODE', env('APP_ENV') === 'local' ? 'log' : 'off'),
];
