<?php

return [
    /*
    | Días que se conserva el progreso diario de misiones (missions:prune). La tabla crece ~1 fila por jugador,
    | misión y día; pasado este plazo el detalle ya no aporta (las métricas miran el rango reciente). 0 = no purgar.
    */
    'prune_days' => (int) env('MISSIONS_PRUNE_DAYS', 180),

    'overview_cache_seconds' => 120,
];
