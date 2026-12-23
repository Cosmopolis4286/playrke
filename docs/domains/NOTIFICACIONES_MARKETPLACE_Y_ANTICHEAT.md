# Notificaciones, marketplace y anti-trampa: resultados

Regla del proyecto: todo dato guardado para métricas tiene su endpoint y su vista.

| Dato | Endpoint | Vista |
|---|---|---|
| Resumen diario de notificaciones por tipo (`notification_daily_stats`: enviadas, leídas, minutos hasta leer) | `GET /admin/notifications/stats?from=&to=` (permiso `users.view`) | Monitoreo → **Notificaciones** (`/admin/notifications-stats-page`) |
| Publicaciones, órdenes, escrows, disputas y comisiones del marketplace | `GET /admin/marketplace/outcomes?from=&to=` (`marketplace.manage`) | Monitoreo → **Marketplace y anti-trampa** (`/admin/outcomes-page`), bloque Marketplace |
| Señales anti-cheat por tipo y juego, suspensiones y su resultado (`user_suspensions.outcome`) | `GET /admin/anticheat/outcomes?from=&to=` (`anticheat.view` o `anticheat.manage`) | Misma página, bloque Anti-trampa; el resultado se elige al resolver una suspensión en la ficha del usuario |

## Notificaciones

- `notifications:rollup-stats` (diario 00:10 UTC, idempotente) recalcula los últimos 8 días para capturar lecturas tardías. `notifications:prune` borra las notificaciones a los 30 días; el resumen se conserva. La migración rellenó lo que aún existía.
- «Tiempo medio» = minutos entre el envío y la lectura, solo de las leídas. Una notificación sin leer no cuenta en ese promedio.

## Marketplace

- Conversión = publicaciones vendidas / publicaciones creadas en el rango. «Tiempo hasta vender» usa la última actualización de la publicación vendida.
- Volumen y comisiones salen de los escrows liberados (`RELEASED`), por moneda. «Disputa» = escrows en disputa o con resolución.

## Anti-trampa

- Al resolver una suspensión se elige el resultado: **Falso positivo**, **Confirmada** u **Otro** (`outcome`). La tasa de falsos positivos = falsos positivos / (falsos positivos + confirmadas); las resueltas antes de esta función aparecen como «Sin clasificar» y las expiradas automáticamente no tienen resultado.
- La página abre con `marketplace.manage` o `anticheat.view`; cada bloque se carga con su propio permiso y un 403 en uno no oculta el otro. El elemento de menú requiere `marketplace.manage`.

Telegram como canal adicional (conexión del usuario, envío en cola y entrega por tipo): ver `docs/domains/TELEGRAM.md`.
