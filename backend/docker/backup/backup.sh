#!/bin/sh
# Respaldo periódico de una base de datos (MySQL o PostgreSQL) dentro de su contenedor `backup-*`.
#
# Cada BACKUP_INTERVAL_HOURS escribe un archivo comprimido en /backups/<tipo>/ y borra los de más de
# BACKUP_RETENTION_DAYS días. El archivo se escribe como .tmp y solo se renombra si el volcado terminó bien
# y no está vacío, así nunca queda un respaldo a medias que parezca bueno. Si falla, NO se borra nada:
# los respaldos viejos se conservan y el error queda en el log del contenedor (docker logs).
#
# Variables: BACKUP_KIND (mysql|postgres), BACKUP_HOST, BACKUP_DATABASE, BACKUP_USER, BACKUP_PASSWORD,
# BACKUP_INTERVAL_HOURS (24), BACKUP_RETENTION_DAYS (14), BACKUP_ONCE=1 (una sola vez y salir),
# BACKUP_EXTRA_ARGS (opcional, para pruebas).
set -u

KIND="${BACKUP_KIND:?falta BACKUP_KIND}"
HOST="${BACKUP_HOST:?falta BACKUP_HOST}"
DB="${BACKUP_DATABASE:?falta BACKUP_DATABASE}"
USER_NAME="${BACKUP_USER:?falta BACKUP_USER}"
INTERVAL_HOURS="${BACKUP_INTERVAL_HOURS:-24}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
DIR="${BACKUP_DIR:-/backups}/${KIND}"
EXTRA="${BACKUP_EXTRA_ARGS:-}"

mkdir -p "$DIR" || exit 1

log() { printf '[backup-%s] %s %s\n' "$KIND" "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"; }

dump_once() {
    stamp="$(date -u '+%Y%m%d-%H%M%S')"
    case "$KIND" in
        mysql)
            file="$DIR/${DB}-${stamp}.sql.gz"
            # El estado de mysqldump se guarda aparte: en un pipe, sh solo vería el de gzip y un volcado
            # fallido (contraseña mala, base caída) parecería correcto.
            rm -f "$file.status"
            { MYSQL_PWD="${BACKUP_PASSWORD:-}" mysqldump -h "$HOST" -u "$USER_NAME" \
                --single-transaction --routines --triggers --events --no-tablespaces $EXTRA "$DB"; \
                echo $? > "$file.status"; } | gzip -9 > "$file.tmp"
            status="$(cat "$file.status" 2>/dev/null || echo 1)"
            rm -f "$file.status"
            ;;
        postgres)
            file="$DIR/${DB}-${stamp}.dump"
            PGPASSWORD="${BACKUP_PASSWORD:-}" pg_dump -h "$HOST" -U "$USER_NAME" -d "$DB" \
                --format=custom --compress=6 --no-owner $EXTRA -f "$file.tmp"
            status=$?
            ;;
        *)
            log "BACKUP_KIND desconocido: $KIND"
            return 1
            ;;
    esac

    # pipefail no existe en sh: comprobamos aparte que el archivo exista, tenga contenido y sea válido.
    if [ "$status" -ne 0 ] || [ ! -s "$file.tmp" ]; then
        log "ERROR: el volcado falló (código $status). No se borra ningún respaldo anterior."
        rm -f "$file.tmp"
        return 1
    fi
    # mysqldump termina con «-- Dump completed»: si falta, el volcado quedó cortado.
    if [ "$KIND" = "mysql" ] && ! { gzip -t "$file.tmp" 2>/dev/null && gzip -dc "$file.tmp" | tail -n 5 | grep -q 'Dump completed'; }; then
        log "ERROR: el archivo comprimido está dañado o incompleto. No se borra ningún respaldo anterior."
        rm -f "$file.tmp"
        return 1
    fi
    if [ "$KIND" = "postgres" ] && command -v pg_restore >/dev/null 2>&1 && ! pg_restore --list "$file.tmp" >/dev/null 2>&1; then
        log "ERROR: el volcado de PostgreSQL no es legible. No se borra ningún respaldo anterior."
        rm -f "$file.tmp"
        return 1
    fi

    mv "$file.tmp" "$file"
    log "OK: $file ($(wc -c < "$file") bytes)"
    return 0
}

prune() {
    removed="$(find "$DIR" -type f \( -name '*.sql.gz' -o -name '*.dump' \) -mtime +"$RETENTION_DAYS" -print -delete | wc -l)"
    log "Retención: $removed respaldo(s) de más de $RETENTION_DAYS días eliminados."
}

while true; do
    # Esperar a que la base responda antes de intentar el primer volcado.
    if dump_once; then
        prune
        rc=0
    else
        rc=1
    fi
    [ "${BACKUP_ONCE:-0}" = "1" ] && exit "$rc"
    sleep "$((INTERVAL_HOURS * 3600))"
done
