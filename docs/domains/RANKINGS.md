# Rankings y leaderboards

Cinco rankings: ganadores semanales (landing pública), Trivia (general/mes/semana), ranking de habilidad de Trivia, Stop y vendedores (superadmin, sin cambios). Parámetros en `config/rankings.php`.

## Reglas
- **Habilidad (Elo) sin pérdidas.** `SkillRatingService::updateAfterGame($ranks, $gameId)` corre en una transacción que (1) registra la partida en `trivia_rating_applications` (clave primaria = idempotente; un reintento del job no la suma dos veces ni depende de Redis) y (2) lee las filas de rating con `lockForUpdate` ordenadas por usuario. Antes dos partidas simultáneas con un mismo jugador se pisaban: 3 procesos × 25 partidas → 27 de 75 aplicadas (se perdía el 64 %).
- **Solo `username`, nunca ids ni nombre real.** Los leaderboards de Trivia y Stop ya no envían `player_id`/`user_id` (Stop marca la fila propia con `is_me`). El ranking público de ganadores y el ticker (`WinEvent::maskedWinnerName`) enmascaran el *username*, no el nombre real (antes mostraban las 3 primeras letras del nombre).
- **Desempates deterministas.** Ganadores: monto → nº de premios → id. Trivia: puntaje → victorias → id. Habilidad: rating → podios → id. Stop: victorias → puntos → id, y `rankOf` usa el mismo criterio (el puesto propio coincide con la tabla).
- **Mínimo de partidas.** Trivia «all»: `RANKINGS_TRIVIA_MIN_GAMES` (3); semana y mes no exigen mínimo. Habilidad: `RANKINGS_SKILL_MIN_GAMES` (5). Stop: `stop.stats.min_games_for_ranking`.
- **Caché.** Ganadores 60 s (`RANKINGS_CACHE_SECONDS`); Trivia «all» 300 s (`RANKINGS_TRIVIA_ALL_CACHE_SECONDS`, recorre todo el histórico), semana/mes y habilidad 60 s.
- **`wins` del rating = podios (top 3)**, no solo el primer puesto; la vista lo llama «Podios». Los demás rankings cuentan victoria solo con el primer puesto.
- Índice `idx_win_events_ranking (prize_kind, created_at, user_id)` en `platform_win_events`.

## Vistas
- `GET /trivia/skill-ranking?tier=` (permiso `games.trivia.leaderboard.view`): ranking de habilidad, filtro por tier, tu puesto.
- Negocio › Rankings (`GET /admin/rankings/overview`, `users.view`): clasificados por ranking, distribución por tier, partidas aplicadas por día y estado de la caché. Solo conteos.

## Despliegue
Migraciones `trivia/2027_01_15_000001` (tabla de aplicaciones) y `2027_01_15_000002` (índice). El historial de aplicaciones empieza con este despliegue.
