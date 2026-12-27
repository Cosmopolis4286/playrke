# KYC (verificación de identidad)

## Flujo
Jugador: `POST /kyc/submit` (10/min, tope diario `KYC_MAX_SUBMISSIONS_PER_DAY`=5) → documento `pending`.
Revisor (`kyc.manage`): `POST /admin/kyc/{id}/approve|reject` (30/min). `kyc.view` solo ve cola, detalle e imágenes.

## Reglas de consistencia
- Aprobar/rechazar corre en transacción con `lockForUpdate` del documento y del jugador, y **solo si el documento sigue `pending`** (si no: 422 «ya fue revisado o reemplazado»).
- Nadie revisa su propio documento.
- Rechazar un documento nunca baja a un jugador ya `VERIFIED`.
- Enviar uno nuevo marca los pendientes anteriores como `superseded` (no cuentan como rechazos en la tasa) y **borra sus archivos**; si falla el guardado se borran los archivos del intento.
- Se eliminó la copia de approve/reject bajo `/kyc/{id}/…` (sin límite de frecuencia y devolvía mensajes de excepción).
- Al decidir: notificación al jugador + evento de seguridad (`kyc_approved` / `kyc_rejected`) y se invalida la caché de estadísticas.

## Datos y privacidad
- `document_number` va **cifrado** (cast `TolerantEncrypted`, tolera filas viejas en claro). `document_number_hash` = HMAC(tipo + número normalizado) con `APP_KEY`, indexado: detecta el mismo documento en varias cuentas (insignia «doc. compartido» en la cola y lista de cuentas en el detalle). Si se rota `APP_KEY` hay que recalcular ambos campos.
- Los archivos se guardan en `storage/app/private/kyc/{userId}/`, con extensión según el **contenido** y sin metadatos EXIF (GPS, modelo del móvil) — `ImageSanitizer`.
- Las imágenes se sirven con `Cache-Control: no-store, private`.
- `kyc_access_logs`: quién abrió el detalle, cada imagen o exportó el CSV (+ IP). Endpoint `GET admin/kyc/{id}/access-log`. Retención `KYC_ACCESS_LOG_DAYS`=730.
- El CSV de exportación exige `kyc.manage` y neutraliza fórmulas (`=`, `+`, `-`, `@`).

## Retención (`kyc:prune`, diario 03:30)
| Qué | Plazo |
|---|---|
| Archivos de rechazados | `KYC_RETENTION_REJECTED_DAYS` (180) |
| Archivos de reemplazados | 30 días (red de seguridad) |
| Archivos de aprobados | **No se borran** salvo `KYC_RETENTION_APPROVED_DAYS` (decisión legal por país) |
| Huérfanos (usuario borrado, intentos fallidos) | siempre, si tienen > 1 día |

La fila queda como historial con `files_purged_at`.

## Rendimiento (300 000 documentos, MariaDB)
- Estadísticas del panel: 5 conteos (166 ms) → una pasada + caché 30 s (`KYC_STATS_CACHE_SECONDS`).
- Cola de pendientes: 14 ms → 0,8 ms con índice `(status, created_at)`; `(status, reviewed_at)` para «resueltos hoy».
- Búsqueda de documento duplicado: 327 ms → 0,4 ms con `document_number_hash`.
