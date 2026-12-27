# Logros — seguridad, rendimiento y métricas

## Reglas
- **El cliente no aporta contexto.** `POST /profile/achievements/check` re-evalúa con datos reales; antes reenviaba `context` y se podía forjar `lucky_winner` (y su XP). Los logros `custom` (`lucky_winner`, `early_bird`, `night_owl`) solo se deciden desde servidor, al terminar una partida (`GameCompletionService`).
- **Desbloqueo atómico por logro** (`Achievement::unlockForUser`): fila + XP en una transacción; si otra petición ya lo desbloqueó (índice único) devuelve `null`, sin XP doble. Un fallo en un logro no deshace los demás. Solo se notifica lo que esa llamada desbloqueó.
- **`mark-seen` / `mark-all-seen` filtran por usuario** (antes marcaban los de todos los jugadores).
- **Logros ocultos** sin desbloquear no revelan código, nombre, descripción ni requisito.
- **Progreso real** también en los bloqueados (`current/total/percentage`).

## Rendimiento
`UserAchievementMetrics` calcula cada métrica (partidas, ganadas, ganancias, nivel, referidos) como mucho una vez por chequeo y solo si hace falta: de 14 a 5 consultas en un chequeo sin desbloqueos. Las definiciones activas se cachean 10 min (`Achievement::activeCached()`, se invalidan al guardar/borrar). Listado y estadísticas ya no hacen consultas por logro.

## Endpoints (`/profile/achievements/…`)
`GET /` (desbloqueados), `/all` (todos con progreso), `/unlocked`, `/unseen`, `/stats`; `POST /mark-seen`, `/mark-all-seen`, `/check` (throttle). `unlocked` y `all` estaban rotos (500 / sin ruta) y la pestaña de logros del perfil dependía de ellos.

## Métricas (Negocio › Logros, permiso `users.view`)
`GET /admin/achievements/overview?from=&to=`: desbloqueos por logro (total, en rango, % de jugadores), logros que nadie ha logrado (requisito mal calibrado), XP repartido, desbloqueos por día y avisos sin ver. Solo conteos, sin identificar jugadores.
