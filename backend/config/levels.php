<?php

return [
    /*
    | Nivel máximo. Más allá la curva (1000 x 1,2^(n-1)) pide cifras absurdas; al llegar se sigue acumulando total_xp
    | pero el nivel no sube.
    */
    'max_level' => (int) env('LEVELS_MAX_LEVEL', 100),

    /*
    | Tope diario de XP por origen (clave = XpTransaction::SOURCE_*). Vacío = sin tope (comportamiento actual).
    | Ejemplo: ['game' => 2000]. Solo cuenta grants positivos del día (UTC).
    */
    'daily_cap_by_source' => [],

    /* Días que se conserva el historial de XP (xp:prune). 0 = no purgar. */
    'history_days' => (int) env('XP_HISTORY_DAYS', 365),

    'leaderboard_cache_seconds' => 60,
    'overview_cache_seconds' => 120,
];
