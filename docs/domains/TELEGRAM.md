# Avisos por Telegram

Un bot de Telegram reenvía ciertas notificaciones de la plataforma al chat privado del jugador. La notificación interna se crea siempre; Telegram es un canal adicional y opcional.

## Cómo funciona

1. **Conectar:** en Perfil → Preferencias → Telegram el usuario toca «Conectar Telegram». El servidor crea un código de un solo uso (10 min, en caché) y devuelve el enlace `https://t.me/<bot>?start=<código>`. Al tocar «Iniciar» en el bot, el webhook consume el código y guarda el chat (`telegram_links`). La pantalla se actualiza sola.
2. **Enviar:** `NotificationService::create()` encola `SendTelegramNotificationJob` si el tipo está en `config('telegram.notify_types')` y el usuario tiene el enlace activo. El resultado queda en `notifications.telegram_status` (`sent` / `failed` / `blocked`).
3. **Pausar o salir:** el interruptor de la tarjeta, o `/stop` y `/resume` en el chat. «Desconectar» borra el vínculo.
4. **Bloqueo:** si Telegram responde 403 (el usuario bloqueó el bot) el vínculo se marca `blocked_at` y no se vuelve a intentar hasta que el usuario lo reconecte o escriba `/resume`.
5. **Fallos temporales** (red, 429, 5xx): el job reintenta 3 veces con espera creciente; si se agotan queda `failed`.

## Qué se envía

Solo los tipos de `config/telegram.php → notify_types`: `TRIVIA_STARTING_SOON` (nuevo), `TRIVIA_REGISTRATION` y `BINGO_SALE_PAYMENT_REVIEWED`. No se envían saldos ni movimientos de billetera. Los textos se escapan como HTML y el botón «Abrir» solo se agrega si `APP_URL` es https.

**Recordatorio de Trivia:** el comando `trivia:notify-starting-soon` (cada minuto) avisa a los inscritos de una sala programada cuando faltan `telegram.starting_soon_minutes` (10) minutos o menos. Un aviso por sala y jugador (clave en caché por 1 h). Crea la notificación interna (visible en la campana) y, si hay Telegram, también sale por el bot.

## Puesta en marcha (una vez, en el servidor)

1. Crear el bot con @BotFather y copiar su token.
2. Definir en el entorno del servidor (nunca en el repositorio): `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` (sin `@`) y `TELEGRAM_WEBHOOK_SECRET` (una cadena larga al azar).
3. Con `APP_URL` en https, ejecutar `php artisan telegram:set-webhook`.
4. El servidor debe poder salir a `api.telegram.org`. Sin las tres variables la tarjeta de Telegram no aparece.

## Seguridad

- El webhook (`POST /telegram/webhook`, sin CSRF) solo acepta peticiones con la cabecera `X-Telegram-Bot-Api-Secret-Token` igual al secreto (comparación en tiempo constante); si no, 403.
- Solo se atienden chats privados; los grupos se ignoran.
- El código de vinculación es de un solo uso y caduca; un chat pertenece a un solo usuario.
- El token nunca se registra en logs.

## Dato → endpoint → vista

| Dato | Se guarda en | Endpoint | Vista |
|---|---|---|---|
| Chat vinculado, activo/pausado, bloqueado, usuario de Telegram | `telegram_links` | `GET/PUT/DELETE /telegram`, `POST /telegram/link` | Perfil → Preferencias → Telegram |
| Resultado del envío de cada notificación | `notifications.telegram_status/telegram_sent_at` | — | (alimenta el resumen) |
| Entregas por día y tipo (enviadas, fallidas, bloqueadas) | `notification_daily_stats.telegram_*` (`notifications:rollup-stats`) | `GET /admin/notifications/stats` → `telegram` | Admin → Notificaciones → Telegram |
| Usuarios conectados, con avisos activos, que bloquearon el bot, % de conexión | `telegram_links`, `users` | `GET /admin/notifications/stats` → `telegram` | Admin → Notificaciones → Telegram |

Limitación: Telegram no informa si el usuario abrió el mensaje, así que «entregado» significa que Telegram lo aceptó. Los datos de entrega empiezan a acumularse desde que se activa el bot.
