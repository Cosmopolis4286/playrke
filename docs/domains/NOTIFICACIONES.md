# Notificaciones in-app

`NotificationService::create()` guarda la fila (`notifications`), publica `notification.created` en el canal privado `App.Models.User.{id}` y, si el tipo está en `telegram.notify_types` y el jugador vinculó el bot, encola el aviso de Telegram (ver `TELEGRAM.md`).

## Superficie del jugador
- **Campana** (navbar Blade): últimas 25, contador, «Limpiar todo», enlace «Ver todas y preferencias». Abrir el panel marca todas como leídas. Los textos se escapan y los enlaces solo pueden ser rutas internas (`/algo`).
- **Centro** `GET /notifications/center` (`Pages/Notifications/Index.vue`): historial paginado (`GET /notifications?page=&limit=&type=&is_read=` → `{data, has_more, page, unread_count}`), filtro por tipo / solo no leídas, marcar una o todas, borrar y preferencias.
- **Preferencias** `GET|PUT /notifications/preferences` (`{muted_types: []}`): solo se pueden silenciar los tipos de `config('notifications.mutable_types')` (promociones, tasa de cambio, nivel/logros/misiones, invitaciones a Stop (las alertas de juego son operativas y no se silencian)). Dinero, sistema e inscripciones siempre se entregan. Un tipo silenciado no se guarda ni se envía (tabla `notification_muted_types`).

## Fiabilidad
- El broadcast va **en cola** (`notifications`, atendida por el worker general; `NOTIFICATIONS_BROADCAST_QUEUED=false` vuelve al envío síncrono). Además `create()` captura cualquier fallo al publicar: con Reverb caído la notificación se guarda y el flujo que la creó (p. ej. aprobar un retiro) no falla; un job reintentado ya no duplica filas.
- Las listas ya no se cachean (la clave fija ignoraba filtros y límite): con el índice `(user_id, is_read, created_at)` cuestan ~0,4 ms. Solo el contador de no leídas se cachea. El composer del navbar (`View::composer('*')`, corre por cada vista) calcula una vez por petición.

## Retención (`notifications:prune`, diario)
Leídas > `NOTIFICATIONS_PRUNE_READ_DAYS` (90) y **no leídas** > `NOTIFICATIONS_PRUNE_UNREAD_DAYS` (180); antes las no leídas nunca se borraban.

## Métricas
`/admin/notifications/stats` (vista Growth › Notificaciones): enviadas, leídas y tiempo hasta leer por tipo, Telegram, y ahora **backlog** (no leídas acumuladas y > 30 días) y **silenciadas por tipo**.
