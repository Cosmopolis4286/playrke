#!/usr/bin/env bash

# Despliegue de producción de PlayRKE.
# Ejecutar desde cualquier directorio: ./deploy.sh
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

ENV_FILE="$SCRIPT_DIR/.env.prod"
COMPOSE_FILE="$SCRIPT_DIR/docker-compose.prod.yml"

log() { printf '\n[PlayRKE] %s\n' "$*"; }
fail() { printf '\n[ERROR] %s\n' "$*" >&2; exit 1; }

[[ -f "$ENV_FILE" ]] || fail "Falta backend/.env.prod. Créalo y configura secretos reales antes de desplegar."
[[ -f "$COMPOSE_FILE" ]] || fail "No se encontró docker-compose.prod.yml."

command -v docker >/dev/null 2>&1 || fail "Docker no está instalado."
docker info >/dev/null 2>&1 || fail "El daemon de Docker no está disponible."
docker compose version >/dev/null 2>&1 || fail "Se requiere Docker Compose v2 (comando: docker compose)."

# Lee valores sin ejecutar ni hacer source del archivo .env.
# Así evitamos ejecutar accidentalmente contenido arbitrario del archivo.
env_value() {
    local key="$1"
    local line value
    line="$(grep -E "^[[:space:]]*${key}=" "$ENV_FILE" | tail -n 1 || true)"
    [[ -n "$line" ]] || return 1
    value="${line#*=}"
    value="${value%$'\r'}"
    value="${value#\"}"; value="${value%\"}"
    value="${value#\'}"; value="${value%\'}"
    [[ -n "$value" ]] || return 1
    [[ "$value" != *"CHANGE_ME"* && "$value" != *"yourdomain.com"* && "$value" != *"example.com"* ]] || return 1
    printf '%s' "$value"
}

require_env() {
    local key="$1"
    env_value "$key" >/dev/null || fail "La variable $key falta, está vacía o conserva un valor de ejemplo en .env.prod."
}

require_min_length() {
    local key="$1" minimum="$2" value
    value="$(env_value "$key")"
    (( ${#value} >= minimum )) || fail "La variable $key debe tener al menos $minimum caracteres."
}

for key in APP_ENV APP_DEBUG APP_KEY APP_URL FRONTEND_URL APP_DOMAIN ACME_EMAIL \
    DB_CONNECTION DB_HOST DB_PORT DB_ROOT_PASSWORD DB_DATABASE DB_USERNAME DB_PASSWORD \
    DB_TRIVIA_HOST DB_TRIVIA_PORT DB_TRIVIA_DATABASE DB_TRIVIA_USERNAME DB_TRIVIA_PASSWORD \
    REDIS_HOST REDIS_PORT REDIS_PASSWORD CACHE_STORE QUEUE_CONNECTION SESSION_DRIVER \
    BROADCAST_CONNECTION FILESYSTEM_DISK REVERB_HOST REVERB_PORT REVERB_SCHEME \
    REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET \
    VITE_API_URL VITE_REVERB_APP_KEY VITE_REVERB_HOST VITE_REVERB_PORT VITE_REVERB_SCHEME \
    VITE_TURNSTILE_SITE_KEY TURNSTILE_SITE_KEY TURNSTILE_SECRET_KEY \
    SESSION_SECURE_COOKIE LOG_LEVEL; do
    require_env "$key"
done

[[ "$(env_value APP_ENV)" == "production" ]] || fail "APP_ENV debe ser production."
[[ "$(env_value APP_DEBUG)" == "false" ]] || fail "APP_DEBUG debe ser false."
[[ "$(env_value SESSION_SECURE_COOKIE)" == "true" ]] || fail "SESSION_SECURE_COOKIE debe ser true."
[[ "$(env_value DB_CONNECTION)" == "mysql" ]] || fail "DB_CONNECTION debe ser mysql."
[[ "$(env_value DB_PORT)" == "3306" ]] || fail "DB_PORT debe ser 3306."
[[ "$(env_value BROADCAST_CONNECTION)" == "reverb" ]] || fail "BROADCAST_CONNECTION debe ser reverb."
[[ "$(env_value FILESYSTEM_DISK)" == "public" ]] || fail "FILESYSTEM_DISK debe ser public."
[[ "$(env_value APP_KEY)" == base64:* ]] || fail "APP_KEY debe ser una clave Laravel con prefijo base64:."
[[ "$(env_value APP_URL)" == https://* ]] || fail "APP_URL debe usar HTTPS."
[[ "$(env_value FRONTEND_URL)" == https://* ]] || fail "FRONTEND_URL debe usar HTTPS."
[[ "$(env_value VITE_API_URL)" == https://* ]] || fail "VITE_API_URL debe usar HTTPS."
[[ "$(env_value VITE_REVERB_SCHEME)" == "https" ]] || fail "VITE_REVERB_SCHEME debe ser https."
[[ "$(env_value VITE_REVERB_PORT)" == "443" ]] || fail "VITE_REVERB_PORT debe ser 443."
[[ "$(env_value DB_HOST)" == "mysql" ]] || fail "DB_HOST debe ser mysql en la red interna."
[[ "$(env_value DB_TRIVIA_HOST)" == "postgres" ]] || fail "DB_TRIVIA_HOST debe ser postgres en la red interna."
[[ "$(env_value DB_TRIVIA_PORT)" == "5432" ]] || fail "DB_TRIVIA_PORT debe ser 5432."
[[ "$(env_value REDIS_HOST)" == "redis" ]] || fail "REDIS_HOST debe ser redis en la red interna."
[[ "$(env_value CACHE_STORE)" == "redis" ]] || fail "CACHE_STORE debe ser redis."
[[ "$(env_value QUEUE_CONNECTION)" == "redis" ]] || fail "QUEUE_CONNECTION debe ser redis."
[[ "$(env_value SESSION_DRIVER)" == "redis" ]] || fail "SESSION_DRIVER debe ser redis."
[[ "$(env_value REVERB_HOST)" == "reverb" ]] || fail "REVERB_HOST debe ser reverb para la comunicación interna."
[[ "$(env_value REVERB_PORT)" == "8080" ]] || fail "REVERB_PORT debe ser 8080 en la red interna."
[[ "$(env_value VITE_REVERB_APP_KEY)" == "$(env_value REVERB_APP_KEY)" ]] || fail "VITE_REVERB_APP_KEY debe coincidir con REVERB_APP_KEY."
[[ "$(env_value VITE_TURNSTILE_SITE_KEY)" == "$(env_value TURNSTILE_SITE_KEY)" ]] || fail "VITE_TURNSTILE_SITE_KEY debe coincidir con TURNSTILE_SITE_KEY."

require_min_length APP_KEY 48
require_min_length DB_ROOT_PASSWORD 32
require_min_length DB_PASSWORD 32
require_min_length DB_TRIVIA_PASSWORD 32
require_min_length REDIS_PASSWORD 32
require_min_length REVERB_APP_SECRET 32

# Telegram: las tres variables juntas o ninguna (a medias el bot no funciona y nadie lo nota).
telegram_set=0
for key in TELEGRAM_BOT_TOKEN TELEGRAM_BOT_USERNAME TELEGRAM_WEBHOOK_SECRET; do
    env_value "$key" >/dev/null && telegram_set=$((telegram_set + 1))
done
(( telegram_set == 0 || telegram_set == 3 )) || fail "Telegram incompleto: define TELEGRAM_BOT_TOKEN, TELEGRAM_BOT_USERNAME y TELEGRAM_WEBHOOK_SECRET, o ninguna."
(( telegram_set == 0 )) || require_min_length TELEGRAM_WEBHOOK_SECRET 32

# Alertas y respaldos: no impiden desplegar, pero se avisa para que no queden apagadas sin darse cuenta.
if ! env_value LOG_SLACK_WEBHOOK_URL >/dev/null || [[ "$(env_value LOG_STACK || true)" != *slack* ]]; then
    printf '\n[AVISO] Slack desactivado: define LOG_SLACK_WEBHOOK_URL y agrega "slack" a LOG_STACK para recibir alertas críticas.\n'
fi
env_value SENTRY_LARAVEL_DSN >/dev/null || printf '[AVISO] Sentry desactivado: sin SENTRY_LARAVEL_DSN no se envían errores a Sentry.\n'
env_value BACKUP_HOST_DIR >/dev/null || printf '[AVISO] Respaldos solo en el volumen de Docker: define BACKUP_HOST_DIR y programa scripts/backup-offsite.sh para tener copia fuera del servidor.\n'

# Evita que el archivo de secretos quede legible para otros usuarios del host.
chmod 600 "$ENV_FILE"

COMPOSE=(docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE")

log "Validando la configuración efectiva de Docker Compose..."
"${COMPOSE[@]}" config --quiet

log "Construyendo la imagen de producción..."
"${COMPOSE[@]}" build php nginx

# Sin ext-uv, Reverb queda limitado a ~1024 conexiones simultáneas.
log "Verificando ext-uv para Reverb..."
"${COMPOSE[@]}" run --rm --no-deps --entrypoint php php -m | grep -qx uv \
    || fail "La imagen no trae ext-uv: Reverb quedaría limitado a ~1024 conexiones."

log "Iniciando y esperando MySQL, PostgreSQL (Trivia) y Redis..."
"${COMPOSE[@]}" up -d --wait --wait-timeout 180 mysql postgres redis

log "Ejecutando migraciones una sola vez antes de iniciar workers..."
"${COMPOSE[@]}" run --rm --no-deps --entrypoint sh php -c 'php artisan package:discover --ansi && php artisan migrate --force --no-interaction'

# Recrear los workers corta el sorteo en curso: se recupera solo (heartbeat),
# pero los jugadores ven una pausa de 1-2 minutos. Se espera a que terminen
# (hasta DEPLOY_DRAW_WAIT_MINUTES) salvo FORCE_DEPLOY=1.
wait_for_active_draws() {
    local max_minutes="${DEPLOY_DRAW_WAIT_MINUTES:-20}"
    local waited=0
    local active
    while true; do
        active="$("${COMPOSE[@]}" exec -T php php artisan bingo:active-draws 2>/dev/null | tr -dc '0-9')"
        [[ -z "$active" || "$active" == "0" ]] && return 0
        [[ "${FORCE_DEPLOY:-0}" == "1" ]] && { log "FORCE_DEPLOY=1: se despliega con ${active} sorteo(s) en curso."; return 0; }
        (( waited >= max_minutes )) && fail "Hay ${active} sorteo(s) en curso tras ${max_minutes} min. Reintenta luego o usa FORCE_DEPLOY=1."
        log "Hay ${active} sorteo(s) en curso; esperando 60 s antes de reiniciar los workers (${waited}/${max_minutes} min)..."
        sleep 60
        waited=$((waited + 1))
    done
}

log "Verificando sorteos de Bingo en curso..."
wait_for_active_draws

log "Iniciando la aplicación, Reverb, workers, scheduler y proxy..."
"${COMPOSE[@]}" up -d --build --remove-orphans --wait --wait-timeout 300

log "Generando cachés Laravel con el entorno de producción ya cargado en cada servicio..."
for service in php reverb queue bingo-refunds scheduler; do
    "${COMPOSE[@]}" exec -T "$service" php artisan optimize
done
"${COMPOSE[@]}" exec -T php php artisan storage:link

if env_value TELEGRAM_BOT_TOKEN >/dev/null; then
    log "Registrando el webhook de Telegram..."
    "${COMPOSE[@]}" exec -T php php artisan telegram:set-webhook \
        || printf '[AVISO] No se pudo registrar el webhook de Telegram; reintenta con: docker compose exec php php artisan telegram:set-webhook\n'
fi

log "Reiniciando procesos persistentes para que lean la configuración actual..."
"${COMPOSE[@]}" restart queue bingo-refunds scheduler reverb

log "Estado final de los servicios:"
"${COMPOSE[@]}" ps

log "Despliegue completado. Revisa los logs y realiza una prueba funcional antes de habilitar tráfico real."
