<?php

return [
    /*
     * Latido de los workers de cola: cada worker escribe un archivo local que el healthcheck de Docker lee
     * (`php artisan ops:health worker`). Solo se activa en los contenedores de workers (docker-compose.prod.yml);
     * en local y en tests no escribe nada.
     */
    'worker_health' => (bool) env('WORKER_HEALTH_ENABLED', false),
];
