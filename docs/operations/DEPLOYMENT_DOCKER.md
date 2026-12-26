# Despliegue de producción con Docker

Esta guía corresponde exclusivamente al stack de producción ubicado en backend/docker-compose.prod.yml.

> **Importante:** el único Compose de producción mantenido es `backend/docker-compose.prod.yml`. Para desarrollo local usa `backend/docker-compose.hybrid.yml` (Vite en tu equipo) o `backend/docker-compose.dev.yml` (todo en contenedores); ambos con `backend/Dockerfile.dev`. El `docker-compose.dev.yml` de la raíz y `backend/Dockerfile` se eliminaron: eran un stack heredado que ya no podía construirse.

## Arquitectura

- **Traefik:** entrada HTTPS y certificados Let's Encrypt.
- **Nginx:** único servicio HTTP expuesto a Traefik; sirve los recursos públicos y reenvía PHP por FastCGI.
- **PHP-FPM:** ejecuta Laravel.
- **MySQL:** datos principales. **PostgreSQL:** datos de Trivia (conexión `pgsql_trivia`). **Redis:** sesiones, caché y colas, con persistencia `appendonly yes` y política `noeviction`.
- **Respaldos:** `backup-mysql` y `backup-postgres` guardan una copia diaria (ver [Respaldos y alertas](RESPALDOS_Y_ALERTAS.md)).
- **Reverb:** WebSockets.
- **Workers:** colas generales/Bingo y reembolsos de Bingo en procesos separados.
- **Scheduler:** ejecuta las tareas programadas de Laravel.

Traefik no debe enviar tráfico HTTP directamente a PHP-FPM: PHP-FPM habla FastCGI, no HTTP. El servicio Nginx es el puente HTTP/FastCGI.

## Requisitos

- Docker Engine.
- Docker Compose v2.20 o superior (comando docker compose, no el binario antiguo docker-compose).
- Dominio apuntando al servidor y puertos TCP 80/443 disponibles.
- Memoria, almacenamiento y copias de seguridad dimensionados para producción.

## 1. Preparar el entorno

Desde el directorio backend/:

~~~bash
cp .env.prod.example .env.prod
~~~

Edita .env.prod (la plantilla `.env.prod.example` ya trae Redis, PostgreSQL de Trivia, alertas y respaldos; reemplaza todos los `CHANGE_ME`). Como mínimo, establece valores reales para:

| Variable | Requisito |
|---|---|
| APP_ENV | production |
| APP_DEBUG | false |
| APP_KEY | Clave Laravel con prefijo base64: |
| APP_URL | URL HTTPS del dominio |
| FRONTEND_URL | URL HTTPS pública |
| APP_DOMAIN | Dominio sin protocolo |
| ACME_EMAIL | Correo válido para Let's Encrypt |
| DB_CONNECTION, DB_HOST, DB_PORT | mysql, mysql, 3306 |
| DB_ROOT_PASSWORD, DB_PASSWORD | Contraseñas únicas y robustas |
| DB_TRIVIA_HOST, DB_TRIVIA_PORT | postgres, 5432 |
| DB_TRIVIA_DATABASE, DB_TRIVIA_USERNAME, DB_TRIVIA_PASSWORD | Base de Trivia; contraseña de 32+ caracteres |
| REDIS_HOST | redis |
| REDIS_PASSWORD | Secreto robusto |
| CACHE_STORE, QUEUE_CONNECTION, SESSION_DRIVER | redis |
| REVERB_HOST, REVERB_PORT, REVERB_SCHEME | reverb, 8080, http (comunicación interna) |
| REVERB_APP_ID, REVERB_APP_KEY, REVERB_APP_SECRET | Valores únicos y secretos |
| VITE_API_URL | URL HTTPS de la API, por ejemplo https://dominio/api |
| VITE_REVERB_APP_KEY | Debe coincidir con REVERB_APP_KEY |
| VITE_REVERB_HOST | Host público WebSocket, por ejemplo ws.dominio |
| VITE_REVERB_PORT, VITE_REVERB_SCHEME | 443 y https |
| VITE_TURNSTILE_SITE_KEY | Debe coincidir con TURNSTILE_SITE_KEY |
| SESSION_SECURE_COOKIE | true |
| TURNSTILE_SITE_KEY, TURNSTILE_SECRET_KEY | Credenciales reales de Cloudflare Turnstile |
| LOG_LEVEL | Nivel adecuado para producción, por ejemplo error |

Genera secretos fuera del repositorio. Las contraseñas de base de datos/Redis y el secreto Reverb deben tener al menos 32 caracteres. Por ejemplo:

~~~bash
printf 'APP_KEY=base64:%s\n' "$(openssl rand -base64 32 | tr -d '\n')"
openssl rand -hex 32 # contraseña DB/Redis
openssl rand -hex 16 # identificador o clave Reverb
openssl rand -hex 32 # secreto Reverb
~~~

Configura además CACHE_STORE=redis, QUEUE_CONNECTION=redis, SESSION_DRIVER=redis y FILESYSTEM_DISK=public. VITE_API_URL debe apuntar a la API pública HTTPS; VITE_REVERB_HOST debe ser el host público ws.dominio, mientras REVERB_HOST permanece en reverb para la comunicación interna. VITE_REVERB_APP_KEY debe coincidir con REVERB_APP_KEY y VITE_TURNSTILE_SITE_KEY con TURNSTILE_SITE_KEY. No reutilices valores del entorno local ni guardes .env.prod en Git.

## 2. Validar y desplegar

El script valida variables críticas, comprueba la configuración de Compose, construye los assets públicos del frontend con los valores VITE_* de producción, espera a MySQL/Redis, ejecuta las migraciones una sola vez y luego inicia el stack.

~~~bash
chmod +x deploy.sh
./deploy.sh
~~~

También puede ejecutarse desde otro directorio usando la ruta al script.

El script también valida PostgreSQL de Trivia, exige que Telegram esté completo o ausente, avisa si Slack, Sentry o la carpeta de respaldos no están configurados y, si hay `TELEGRAM_BOT_TOKEN`, registra el webhook (`telegram:set-webhook`). El script requiere que .env.prod exista previamente. No genera claves ni contraseñas de ejemplo. Si la validación falla, corrige el archivo antes de continuar.

## 3. Despliegue manual

Si necesitas controlar cada paso:

~~~bash
docker compose --env-file .env.prod -f docker-compose.prod.yml config --quiet
docker compose --env-file .env.prod -f docker-compose.prod.yml build php nginx
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --wait --wait-timeout 180 mysql redis
docker compose --env-file .env.prod -f docker-compose.prod.yml run --rm --no-deps --entrypoint sh php -c 'php artisan package:discover --ansi && php artisan migrate --force --no-interaction'
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --build --remove-orphans --wait --wait-timeout 300
for service in php reverb queue bingo-refunds scheduler; do docker compose --env-file .env.prod -f docker-compose.prod.yml exec -T "$service" php artisan optimize; done
docker compose --env-file .env.prod -f docker-compose.prod.yml exec -T php php artisan storage:link
docker compose --env-file .env.prod -f docker-compose.prod.yml restart queue bingo-refunds scheduler reverb
~~~

Las migraciones se ejecutan explícitamente una sola vez antes de iniciar los workers. El entrypoint solo genera el manifiesto de paquetes con el entorno ya cargado; no ejecuta migraciones, evitando carreras entre PHP-FPM, workers, Reverb y scheduler. Las cachés se generan en cada contenedor porque sus sistemas de archivos no son compartidos.

## 4. Verificación posterior

~~~bash
docker compose --env-file .env.prod -f docker-compose.prod.yml ps
docker compose --env-file .env.prod -f docker-compose.prod.yml logs --tail=200 php nginx queue bingo-refunds scheduler reverb
~~~

Antes de habilitar tráfico real, verifica:

- HTTPS y renovación de certificados.
- Acceso a la aplicación a través de Nginx/Traefik.
- Conexión a MySQL y Redis.
- Conexión WebSocket de Reverb.
- Procesamiento de colas generales y bingo-refunds.
- Ejecución del scheduler.
- Lectura/escritura de archivos públicos.
- Flujos de compra, sorteo, premio y reembolso en staging.

## Operación

Ver logs:

~~~bash
docker compose --env-file .env.prod -f docker-compose.prod.yml logs -f
~~~

Reiniciar workers después de desplegar código:

~~~bash
docker compose --env-file .env.prod -f docker-compose.prod.yml restart queue bingo-refunds scheduler reverb
~~~

Detener el stack:

~~~bash
docker compose --env-file .env.prod -f docker-compose.prod.yml down
~~~

No utilices down -v en producción: eliminaría volúmenes persistentes. Mantén copias de seguridad verificadas de MySQL y de los archivos públicos antes de cambios de esquema o despliegues importantes.

## Scheduler, cola y recursos (resiliencia)

- **Scheduler:** el contenedor corre `php artisan schedule:work` y todos los comandos de `routes/console.php` (`schedule_dynamic`) se ejecutan en segundo plano. Antes, un comando colgado (una llamada externa sin respuesta) atrasaba a todos los demás, incluidos `bingo:start-pending-draws` y `trivia:recover-stuck-games`.
- **Candado de solapamiento de 30 min** (antes 24 h por defecto): si el scheduler muere con un comando en curso, p. ej. al recrear contenedores en un despliegue, ese comando vuelve a correr en cuanto vence el candado y no al día siguiente.
- **Cola de Redis:** `REDIS_QUEUE_RETRY_AFTER` (720 s por defecto) debe ser mayor que el `--timeout` de los workers (600 s el de la cola general). Con menos, un trabajo largo se entregaba a un segundo worker mientras el primero seguía con él. El worker del sorteo de Bingo usa su propia conexión (`BINGO_DRAW_QUEUE_RETRY_AFTER`, 5400 s).
- **Redis:** `--maxmemory ${REDIS_MAXMEMORY:-512mb}` con `noeviction`: al llegar al tope fallan las escrituras de forma visible, en vez de crecer hasta que el sistema operativo mate a Redis y se lleve sesiones, caché y cola. Súbelo en `.env.prod` si el servidor tiene RAM de sobra y vigila `used_memory` en `redis-cli info memory`.
- **Logs de contenedores:** todos los servicios rotan con `json-file` (10 MB × 5 archivos). Antes no había límite y los logs de `queue`/`scheduler`/`reverb` podían llenar el disco.
- **Guarda en CI:** `tests/Unit/Infrastructure/ProductionOperationsGuardTest.php` falla si un comando programado no corre en segundo plano o su candado supera 60 min, si un worker tiene `--timeout` mayor que su `retry_after`, o si falta el tope de Redis o la rotación de logs en algún servicio.
- **Healthchecks de latido:** `queue`, `queue-bingo-draw`, `bingo-refunds`, `scheduler` y `reverb` ya no cuentan como sanos solo por tener el proceso vivo. Cada worker escribe un latido local (`storage/framework/health/worker.json`, eventos `Looping`/`JobProcessing`/`JobProcessed`, solo con `WORKER_HEALTH_ENABLED=true`) y `php artisan ops:health worker` falla si lleva más de 120 s sin latir o si un trabajo supera su tope (700 s la cola general, 200 s reembolsos, 6000 s el sorteo, que no late durante el trabajo). El scheduler escribe un latido por minuto (`ops:scheduler-heartbeat`, fuera del panel: no se puede desactivar) y `ops:health scheduler` falla pasados 180 s; `reverb` comprueba que escuche en el puerto 8080. `docker compose ps` los muestra `healthy`/`unhealthy`, y el `up --wait` del despliegue falla si alguno no llega a sano.
- **Reinicio automático (opcional):** Docker **no** reinicia por sí solo un contenedor `unhealthy` (`restart:` solo actúa si el proceso sale). Para eso está el servicio `autoheal` (perfil desactivado por defecto): `docker compose -f docker-compose.prod.yml --env-file .env.prod --profile autoheal up -d autoheal`. **Riesgo:** monta `/var/run/docker.sock`, que equivale a acceso root al servidor; actívalo solo si lo aceptas. Sin él, un worker colgado se ve en `docker compose ps` y se reinicia a mano (`docker compose restart queue`).
- **Unirse a una sala de Trivia** (`POST /trivia-game/room/{id}/join`) lleva el límite `trivia-join`: 10 intentos por minuto por jugador y sala (429 al pasarlo).

## Imágenes Docker: desarrollo vs producción

Son dos imágenes distintas a propósito: la de desarrollo prioriza arrancar rápido y depurar; la de producción, ser pequeña, estar endurecida y no cambiar bajo los pies.

| | Desarrollo (`Dockerfile.dev`, `docker-compose.hybrid.yml` / `.dev.yml`) | Producción (`Dockerfile.prod`, `docker-compose.prod.yml`) |
|---|---|---|
| Código | Bind mounts desde tu equipo (cambios al instante) | Copiado a la imagen; OPcache sin revalidar (`validate_timestamps=0`) |
| Frontend | Vite en tu equipo (HMR); la imagen **no** lleva Node | Etapa `assets` (Node 22) compila con Vite; la imagen final **no** lleva Node |
| PHP | `artisan serve` con 4 workers (hybrid) o PHP-FPM; Xdebug instalado, apagado (`xdebug.mode=off`) | PHP-FPM + supervisor; sin Xdebug; `display_errors=Off`, `expose_php=Off`, `zend.assertions=-1` |
| Dependencias de Composer | Con las de desarrollo | `--no-dev`, autoloader optimizado y autoritativo |
| Bases de datos | Puertos publicados **solo en `127.0.0.1`**; MySQL con `performance_schema` apagado (cientos de MB menos de RAM) | Sin puertos publicados; memoria ajustable (`MYSQL_INNODB_BUFFER_POOL_SIZE`, `POSTGRES_SHARED_BUFFERS`) |
| Redis | Sin persistencia, `allkeys-lru` | AOF, `noeviction`, contraseña y `--maxmemory` |

**Qué cambió en esta revisión y por qué importa**

- **Límites de PHP que ahora sí se aplican.** Las imágenes oficiales de PHP no traen `php.ini`, y las variables `PHP_MEMORY_LIMIT`, `PHP_UPLOAD_MAX_FILESIZE`, `PHP_POST_MAX_SIZE` y `PHP_MAX_EXECUTION_TIME` que declaraban los Dockerfiles no las lee ni PHP ni Laravel: en la práctica regían los valores de fábrica (`upload_max_filesize=2M`, `post_max_size=8M`, `memory_limit=128M`) mientras KYC valida 3 archivos de hasta 10 MB (una foto de móvil de más de 2 MB fallaba). `docker/php/app.ini` las expande con `${VAR:-defecto}` (100M / 100M / 512M / 300): se pueden cambiar por servicio en el compose sin reconstruir la imagen. Una guarda de CI (`DockerImagesGuardTest`) falla si el límite baja de lo que valida la app.
- **Producción se construye más rápido y pesa menos.** Se eliminó la etapa que compilaba todas las extensiones de PHP una segunda vez solo para ejecutar `composer install` (ahora usa la imagen `composer:2`). El frontend tiene su propia etapa: un cambio en PHP ya no recompila Vite, ni al revés. La imagen final no instala ni borra Node, y `tests/`, `docs/`, `frontend/`, volcados `dump.rdb`, etc. no entran en una capa (un `rm` posterior no devuelve el espacio). Composer y pnpm usan cachés de BuildKit. Sin `VITE_API_URL` el build ahora **falla** (antes se saltaba el frontend en silencio) y comprueba que las extensiones de PHP cargan.
- **Nginx** comprime JS/CSS/JSON (`gzip`), sirve `/build/*` (nombres con hash) con caché de un año `immutable` y 404 si el archivo no existe, y usa buffers de FastCGI para respuestas grandes.
- **Desarrollo más liviano.** La imagen dev ya no se queda con los paquetes de compilación (`-dev`) ni con Node + pnpm + todas las dependencias del frontend (Vite corre en tu equipo); el contexto de build excluye `storage/`, `public/build` y los volcados de Redis (antes ~116 MB). Si necesitas Node dentro del contenedor: `build.args: { WITH_NODE: "1" }`.
- **Desarrollo más rápido.** `artisan serve` pasa de 1 a 4 procesos (`PHP_CLI_SERVER_WORKERS`; Laravel exige `--no-reload`, así que si cambias `.env.dev` reinicia el contenedor `php`).
- **Desarrollo más seguro.** MySQL, PostgreSQL, Redis (sin contraseña), Mailpit y el panel de Traefik ya no se publican en todas las interfaces, solo en `127.0.0.1`.

**Variables de interpolación del compose de desarrollo.** `docker compose -f docker-compose.hybrid.yml` lee `${DB_ROOT_PASSWORD}` y similares de `backend/.env` o de `--env-file`; las de `env_file: .env.dev` solo llegan a los contenedores. Arráncalo con `--env-file .env.dev` (como en `dev-hybrid.bat`) o, si lo lanzas desde una tarea del IDE, añade ese argumento: sin él, MySQL arranca con la contraseña root vacía y falla.

## Cuántos workers de sorteo de Bingo (`BINGO_DRAW_WORKERS`)

Cada sorteo en vivo ocupa **un proceso worker de la cola `bingo-draw` durante toda la ronda** (duerme entre ficha y ficha). Los workers que hacen falta son, por tanto, las salas que se sortean **a la vez**, no las que existen. Si hay más salas simultáneas que workers, la sala sobrante espera en cola y empieza tarde (la alerta `BINGO_START_DELAY_ALERT_SECONDS` lo avisa).

```bash
docker compose -f docker-compose.prod.yml exec php php artisan bingo:draw-capacity --hours=24
```

El comando mira las salas programadas, calcula el máximo solapamiento (duración por ronda = fichas × `time_chip`; en ritmo de presentador se supone `--host-chip-seconds`), suma 1 de reserva para reanudar una sala si un worker cae, y compara con `BINGO_DRAW_WORKERS`. Sale con error si faltan. Es una **cota conservadora**: supone que cada ronda dura todas las fichas, y casi todas terminan antes con el primer ganador.

Memoria medida: un worker recién arrancado ocupa ~60 MB; cada cartón en memoria suma ~2 KB (10 000 cartones ≈ 19 MB extra). Con `--max-time=3600` el worker se recicla cada hora. Este cálculo **no sustituye una prueba de carga con Reverb real**, que no se ha hecho.
