# Misiones diarias — concurrencia, caché y métricas

## Cómo funciona
Al terminar cada partida (`GameCompletionService`) se llama a `DailyMissionService::recordParticipation`: suma 1 a las misiones `games_played` (y `games_won` si ganó). Al llegar al objetivo se da el XP una sola vez y se notifica. El día es UTC (00:00 UTC); la pestaña de misiones del perfil muestra cuánto falta y a qué hora local cae.

## Endurecimiento
- **Sin pérdida de progreso por carreras.** La fila del día se garantiza antes de bloquearla (`ensureProgressRow`, tolera el índice único) y la transacción reintenta 3 veces ante deadlock. Antes, dos partidas que terminaban a la vez chocaban y ese progreso se perdía (el reintento de Trivia salta a quien ya tiene participación).
- **Cada misión se cuenta aislada**: un fallo en una no deja sin contar a las demás.
- **Caché del catálogo** (`DailyMission::activeCached()`, 10 min, se invalida al guardar/borrar): `todayStatus` baja de 2 a 1 consulta por carga de página y el fin de partida ya no consulta el catálogo.
- **XP de usuarios nuevos**: `User::getOrCreateLevel()` creaba una fila nueva en `user_levels` en cada grant sobre la misma instancia (no había índice único: el `->unique()` original se aplicó a la FK, no a la columna), así que el XP de la misión se perdía o quedaba repartido. Ahora usa `firstOrCreate` + `setRelation`, y la migración `2027_01_13_000002` fusiona duplicados (suma de `total_xp`, recalcula nivel) y añade el índice único.
- **Purga** `missions:prune` (diario 03:40 UTC): borra progreso de más de `MISSIONS_PRUNE_DAYS` (180; 0 = no purgar). Índice `(date, daily_mission_id)` para métricas y purga.

## Métricas (Negocio › Misiones diarias, `users.view`)
`GET /admin/missions/overview?from=&to=`: por misión, empezadas, completadas, % de completado, jugadores, tiempo medio hasta completar y XP repartido (según la configuración actual); totales y detalle por día. Solo conteos.

## Pendiente (producto)
Reiniciar a medianoche local del jugador requiere guardar una zona horaria por usuario; hoy el reinicio es único (00:00 UTC).
