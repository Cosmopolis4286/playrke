# Entregas: correo y notificaciones push

## Correo
- **Todo por cola, con reintentos.** Verificación de correo y recuperación de contraseña (`QueuedVerifyEmail`, `QueuedResetPassword`) y todos los mailables (`DeliversReliably`: 3 intentos, espera 60 s / 300 s, cabecera `X-PlayRKE-Type`). Antes el reenvío de verificación y `forgot-password` enviaban dentro de la petición: con el SMTP caído daban 500 solo para correos existentes (permitía saber qué cuentas existen). La respuesta de `forgot-password` ya no depende del SMTP.
- **Resumen semanal de billetera.** El CSV se escribe una sola vez en `storage/app/reports/` (por bloques de 1000, solo `username`, sin nombre ni correo) y cada correo lleva la ruta, no el contenido: antes el CSV viajaba en cada payload de cola (1,3 MB por destinatario con 10 000 movimientos; 6,7 MB con 50 000, con un límite de paquete de 16 MB). También se corrigió una consulta ambigua (`created_at`/`status` con JOIN) que hacía fallar el cálculo del resumen.
- **Alerta de errores** (`logs:alert-threshold`) pasa a cola.
- **Aviso «permiso por expirar»** también por correo al usuario (antes solo a superadmins). Los correos opcionales respetan `is_email_notifications_enabled`, que el usuario cambia en Perfil › Preferencias (`GET/PUT /email-notifications`). Verificación y recuperación se envían siempre.
- **Registro** (`delivery_logs`): tipo, estado (`sent`/`failed`) y dominio del destinatario (nunca la dirección ni el contenido). Un correo cuenta como `failed` cuando agota sus reintentos.
- **Mantenimiento** `delivery:prune` (diario 04:10): poda `delivery_logs` (90 d), `failed_jobs` (14 d) y los CSV (30 d); registra un log crítico si hay más de 20 jobs fallidos, si `MAIL_MAILER` es `log`/`array` en producción o si el remitente sigue siendo `@example.com`. Parámetros en `config/delivery.php`.

## Web Push (navegador)
- Estándar Web Push con VAPID (`minishlink/web-push`). Sin claves el push queda desactivado y la interfaz lo oculta.
- **Activación en el servidor:** `php artisan push:vapid` imprime el par de claves; copiarlas a `.env.prod` (`VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, opcional `VAPID_SUBJECT`) y reiniciar. No pegarlas en chats ni en el repositorio. Cambiar las claves invalida las suscripciones existentes.
- **Suscripción:** Perfil › Preferencias › «Notificaciones del navegador» (`/sw.js` registra el service worker; `GET/POST/DELETE /push`). Un registro por navegador, máximo 5 por usuario. Las claves `p256dh`/`auth` se guardan cifradas.
- **Seguridad:** el servidor hace POST al endpoint registrado, así que solo se aceptan servicios push conocidos (`config/webpush.php › allowed_hosts`: FCM, Mozilla, Apple, Windows), siempre https puerto 443 (evita usar el servidor como proxy, SSRF). El aviso solo lleva título, texto, etiqueta y una ruta interna (nunca URL externa); el service worker tampoco abre orígenes ajenos.
- **Qué se envía:** los mismos tipos que Telegram (`config/webpush.php › notify_types`: trivia por empezar, registro a trivia, pago de Bingo revisado), sin saldos. Respeta los tipos silenciados por el usuario (se filtran antes de crear la notificación).
- **Envío:** `SendWebPushNotificationJob` (cola, 3 intentos). 404/410 del servicio push → se borra la suscripción; 5 fallos seguidos → también. Cada resultado queda en `delivery_logs` (canal `push`).

## Métricas
Negocio › Entregas (correo y push) (`GET /admin/delivery/overview`, `users.view`): enviados/fallidos/caducados por tipo y % de entrega (30 días), dominios de destino, correos por día, jobs fallidos y pendientes, estado de Web Push, mailer activo y avisos de configuración. Solo conteos.

## Despliegue
- Migración `2027_01_16_000001` (tablas `delivery_logs`, `push_subscriptions` y columnas `push_status`/`push_sent_at` en `notifications`).
- Verificar en `.env.prod`: `MAIL_MAILER` (no `log`) y `MAIL_FROM_ADDRESS` reales; opcionalmente las claves VAPID.
- Los workers deben escuchar la cola por defecto (correo y push) como ya hacen para el resto.
