# Niveles y XP — atomicidad, historial y métricas

## Reglas
- **Grants atómicos.** `UserLevelService::addXpToUser` bloquea la fila de `user_levels` (`lockForUpdate`) en una transacción. Antes leía-sumaba-guardaba sin bloqueo y, con procesos en paralelo, se perdía XP (prueba: 4 procesos × 150 grants de 10 XP → esperado 6001, real 2261; tras el arreglo 6001/6001).
- **Historial.** Cada grant o reversión escribe en `xp_transactions` (cantidad con signo, origen, motivo, total y nivel resultantes, causante). Orígenes: `game`, `mission`, `achievement`, `referral`, `admin`, `bridge`, `external_conversion`, `revert`, `other`. Quien llame a `addXpToUser` debe pasar su origen (4.º argumento).
- **Un solo camino para restar:** `revertXp` (atómico, puede bajar de nivel, mínimo 0 XP / nivel 1, registra lo realmente restado). Eliminados `removeXpFromUser`, `resetUserLevel` y `User::addXp` (sin uso, semánticas distintas y sin registro).
- **Tope diario por origen** opcional (`config/levels.php` → `daily_cap_by_source`, p. ej. `['game' => 2000]`). Vacío por defecto = sin tope.
- **Nivel máximo** (`LEVELS_MAX_LEVEL`, 100): al llegar sigue sumando `total_xp` pero no sube de nivel. Columnas de `user_levels` a `bigint` (la curva supera 32 bits hacia el nivel 81).
- `GET /profile/level` ya no escribe: sin fila devuelve el estado inicial.
- `getLeaderboard` (sin ruta) ahora devuelve solo `username`, nivel y XP, máx. 100 filas, con caché 60 s e índice `total_xp`.

## Métricas (Negocio › Niveles y XP, `users.view`)
- `GET /admin/xp/overview?from=&to=`: jugadores por nivel, XP repartido y revertido por origen, XP por día y mayores grants del rango.
- `GET /admin/xp/history?username=`: últimos 100 movimientos de un jugador (para soporte). Solo username, sin datos personales.

## Operación
`xp:prune` (diario 03:50 UTC) borra movimientos con más de `XP_HISTORY_DAYS` (365; 0 = no purgar). El historial empieza con este despliegue: el XP anterior no tiene filas.
