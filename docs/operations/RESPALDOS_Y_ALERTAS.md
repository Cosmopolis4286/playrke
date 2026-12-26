# Respaldos, alertas y configuración de producción

Qué deja listo el repositorio y qué debe hacer una persona en el servidor. Todo lo marcado **(tú)** requiere un dato o una decisión que solo tiene el equipo.

## 1. Redis para caché, cola y sesiones

Ya incluido:

- `docker-compose.prod.yml` ejecuta Redis con `--appendonly yes --appendfsync everysec --maxmemory-policy noeviction`: sobrevive a reinicios y, si se llena, **falla en vez de borrar jobs** en silencio.
- `.env.prod.example` trae `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`; `deploy.sh` se niega a desplegar con otro valor.

**(tú)** Definir `REDIS_PASSWORD` (32+ caracteres). Si migras un servidor existente que usaba base de datos para sesiones/cola, deja que los jobs pendientes terminen antes del cambio (las sesiones abiertas se cierran una vez).

El ciclo de Trivia va por defecto a su propia cola `trivia`, atendida por el servicio `queue-trivia` (`TRIVIA_WORKERS`, 2 réplicas por defecto) y, de respaldo, por el worker general. Tras desplegar, recrea los workers (`docker compose up -d queue queue-trivia`).

Lo mismo con Stop: el cierre y el avance de sus rondas van a la cola `stop` (`STOP_QUEUE`), atendida por `queue-stop` (`STOP_WORKERS`, 2 réplicas por defecto) y, de respaldo, por el worker general. Sin ese servicio levantado, los jobs de Stop esperarían a que el general los tome (más lento): `docker compose up -d queue queue-stop`.

## 2. PostgreSQL de Trivia

El compose de producción no tenía PostgreSQL: la conexión `pgsql_trivia` no tenía a dónde apuntar. Ahora existe el servicio `postgres` (volumen `postgres_data`) y `deploy.sh` espera a que esté sano **antes** de migrar. **(tú)** Definir `DB_TRIVIA_DATABASE`, `DB_TRIVIA_USERNAME` y `DB_TRIVIA_PASSWORD` (32+ caracteres).

## 3. Respaldos

### Qué hace
Los servicios `backup-mysql` y `backup-postgres` (`docker/backup/backup.sh`) escriben cada `BACKUP_INTERVAL_HOURS` (24) un respaldo comprimido y borran los de más de `BACKUP_RETENTION_DAYS` (14):

- MySQL: `mysql/<base>-AAAAMMDD-HHMMSS.sql.gz` (consistente, sin bloquear: `--single-transaction`).
- PostgreSQL: `postgres/<base>-AAAAMMDD-HHMMSS.dump` (formato `custom`).

Cada archivo se escribe como `.tmp` y solo se renombra si el volcado terminó bien (el de MySQL debe traer la línea final «Dump completed»; el de PostgreSQL debe poder listarse con `pg_restore`). Si falla, **no borra ningún respaldo anterior** y deja el error en `docker logs playrke_backup_mysql` / `playrke_backup_postgres`.

### Dónde quedan
- Por defecto, en el volumen de Docker `backups`.
- Con `BACKUP_HOST_DIR=/srv/playrke/backups` en `.env.prod`, en esa carpeta del servidor (recomendado: es la que se copia fuera).

### Destino fuera del servidor — **(tú) decidir**
Un respaldo en el mismo disco no protege de perder el servidor. Opciones (cualquiera funciona con `backend/scripts/backup-offsite.sh`, que usa rclone y **copia sin borrar** en el destino):

| Opción | Cuándo conviene |
|---|---|
| Bucket S3 / Cloudflare R2 / Backblaze B2 | Lo más simple y barato; versionado y retención propios. |
| SFTP/rsync a otro servidor propio | Si ya tienes un segundo equipo. |
| Google Drive / OneDrive | Solo si el equipo ya los usa; menos robusto para volúmenes grandes. |

Pasos: instalar rclone en el servidor, `rclone config` (las credenciales quedan en el servidor, no en el repositorio), poner `BACKUP_HOST_DIR` y programar en el cron del servidor:

```cron
30 4 * * *  BACKUP_HOST_DIR=/srv/playrke/backups BACKUP_OFFSITE_REMOTE=mi-remoto:bucket/playrke /srv/playrke/playrke/backend/scripts/backup-offsite.sh >> /var/log/playrke-offsite.log 2>&1
```

### Restaurar (probar al menos una vez en staging)
```bash
# MySQL (en una base vacía)
gunzip -c mysql/playrke-AAAAMMDD-HHMMSS.sql.gz | docker compose --env-file .env.prod -f docker-compose.prod.yml exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" playrke'

# PostgreSQL (Trivia)
docker compose --env-file .env.prod -f docker-compose.prod.yml exec -T postgres sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists --no-owner' < postgres/trivia-AAAAMMDD-HHMMSS.dump
```
Importante: MySQL (wallet, Bingo) y PostgreSQL (Trivia) son bases distintas y sus respaldos no son del mismo instante; al restaurar ambas, revisa las inscripciones de Trivia contra los cobros del wallet (los comandos de recuperación de Trivia ayudan con las partidas a medias).

Los archivos subidos (`storage_public`) **no** se respaldan aquí: copia ese volumen aparte si guardas ahí documentos de KYC o comprobantes.

## 4. Alertas

### Slack — **(tú)** crear el webhook
1. En Slack: Apps → *Incoming Webhooks* → elegir el canal de alertas → copiar la URL.
2. En `.env.prod` del servidor: `LOG_SLACK_WEBHOOK_URL=<url>` y `LOG_STACK=daily,database,slack`.
3. Solo salen eventos `critical` (excepciones no capturadas), no el ruido normal. Cambiar con `LOG_SLACK_LEVEL`.

### Sentry — **(tú)** crear el proyecto
1. En Sentry: proyecto tipo *Laravel* → copiar el DSN.
2. En `.env.prod`: `SENTRY_LARAVEL_DSN=<dsn>`, `SENTRY_ENVIRONMENT=production`. Dejar `SENTRY_TRACES_SAMPLE_RATE=0.0` (sin trazas de rendimiento) hasta que se necesiten.
3. La integración (`sentry/sentry-laravel`) está en `bootstrap/app.php`; **sin DSN no envía nada**. No se envían datos personales (`send_default_pii` queda en `false`).

### Importante sobre secretos
El DSN, el webhook y las contraseñas viven **solo** en `.env.prod` del servidor (archivo fuera de Git, `chmod 600` lo aplica `deploy.sh`). No hace falta pasarlos por el chat ni por ninguna herramienta: quien administra el servidor los pega directamente en ese archivo.

## 5. Telegram

**(tú)** Crear el bot con @BotFather y definir en `.env.prod`: `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME` (sin `@`) y `TELEGRAM_WEBHOOK_SECRET` (`openssl rand -hex 32`). `deploy.sh` exige las tres juntas (o ninguna) y, tras levantar el stack, ejecuta `php artisan telegram:set-webhook`. El servidor debe poder salir a `api.telegram.org`. Detalle del dominio: `docs/domains/TELEGRAM.md`.

## 6. Lista de verificación tras el primer despliegue

- [ ] `docker compose ps`: `postgres`, `redis`, `mysql` y los dos `backup-*` en estado *healthy/running*.
- [ ] `docker logs playrke_backup_mysql` y `…_postgres` muestran `OK:` con tamaño > 0 (forzar uno ya: `docker compose restart backup-mysql backup-postgres`).
- [ ] Restauración de prueba en staging de ambos respaldos.
- [ ] Copia fuera del servidor funcionando (aparece el archivo en el destino).
- [ ] Alerta de prueba: `docker compose exec php php artisan tinker --execute="Log::critical('Prueba de alerta');"` llega a Slack.
- [ ] Error de prueba visible en Sentry (`php artisan sentry:test`).
- [ ] `docker compose exec redis redis-cli -a "$REDIS_PASSWORD" config get appendonly` → `yes`.
- [ ] Bot de Telegram: vincular una cuenta de prueba desde el perfil y recibir un aviso.
- [ ] `/broadcasting/auth` responde 200 a un jugador inscrito (canales privados de Trivia).
