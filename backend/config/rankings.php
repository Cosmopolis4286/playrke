<?php

return [
    /* Caché (s) del ranking público de ganadores. */
    'cache_seconds' => (int) env('RANKINGS_CACHE_SECONDS', 60),

    /* Trivia: partidas mínimas para aparecer en el ranking general («all»); semana/mes no exigen mínimo. */
    'trivia_min_games' => (int) env('RANKINGS_TRIVIA_MIN_GAMES', 3),

    /* Trivia: caché (s) del periodo «all», que recorre todo el histórico de puntajes. */
    'trivia_all_cache_seconds' => (int) env('RANKINGS_TRIVIA_ALL_CACHE_SECONDS', 300),

    /* Ranking de habilidad: partidas mínimas para aparecer y tamaño de la tabla. */
    'skill_min_games' => (int) env('RANKINGS_SKILL_MIN_GAMES', 5),
    'skill_size' => 100,
];
