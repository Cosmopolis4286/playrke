#!/usr/bin/env bash
# Copia los respaldos locales a un destino FUERA del servidor con rclone (S3, Backblaze B2, Google Drive,
# SFTP, etc.). Se programa en el cron del servidor, p. ej. cada día a las 04:30:
#   30 4 * * *  BACKUP_OFFSITE_REMOTE=playrke-backups:bucket/playrke /srv/playrke/playrke/backend/scripts/backup-offsite.sh
#
# Requisitos: rclone instalado y un «remote» configurado (`rclone config`); BACKUP_HOST_DIR en .env.prod
# apuntando a una carpeta real del servidor (no al volumen de Docker). Las credenciales del destino viven en
# la configuración de rclone del servidor, nunca en el repositorio.
set -Eeuo pipefail

SOURCE="${BACKUP_HOST_DIR:?Define BACKUP_HOST_DIR (carpeta de respaldos del servidor).}"
REMOTE="${BACKUP_OFFSITE_REMOTE:?Define BACKUP_OFFSITE_REMOTE, p. ej. playrke-backups:bucket/playrke}"

command -v rclone >/dev/null 2>&1 || { echo "[backup-offsite] rclone no está instalado." >&2; exit 1; }
[[ -d "$SOURCE" ]] || { echo "[backup-offsite] No existe $SOURCE." >&2; exit 1; }

# copy (no sync): un respaldo borrado o dañado en el servidor nunca se propaga al destino.
rclone copy "$SOURCE" "$REMOTE" --include '*.sql.gz' --include '*.dump' --min-age 1m --log-level INFO
echo "[backup-offsite] $(date -u '+%Y-%m-%dT%H:%M:%SZ') copia completada hacia $REMOTE"
