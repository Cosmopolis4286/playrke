<?php

return [
    // Caché (segundos) de las métricas de conversión de referidos del panel; la cola de revisión nunca se cachea.
    'overview_cache_seconds' => (int) env('REFERRALS_OVERVIEW_CACHE_SECONDS', 120),
];
