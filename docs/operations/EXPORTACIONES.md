# Reportes y exportaciones

## Punto único
Todo CSV se genera con `App\Support\Exports\CsvExport::download()` (o el trait `StreamsCsvExport`, que lo usa). Un test falla si aparece un `streamDownload` o `fputcsv` suelto. Cada export:
- **Limita la frecuencia por persona** (`EXPORTS_PER_MINUTE`=5, `EXPORTS_PER_HOUR`=40, compartido por todos los tipos). Pasado el límite responde 429 con los segundos de espera; los bloqueos se cuentan por día.
- **Queda registrado** en `export_logs`: quién, tipo, formato, estado, filas, duración y los *nombres* de los filtros usados (nunca sus valores ni los datos). Retención 365 días (`EXPORTS_LOG_DAYS`).
- **Corta en `EXPORTS_MAX_ROWS`** (100 000): la última línea del CSV avisa y el registro queda como «cortada».
- **Excel lo abre bien**: BOM UTF-8, `Content-Type: text/csv; charset=UTF-8`, `Cache-Control: no-store, private`, `nosniff`, nombre `tipo-AAAA-MM-DD-HHMMSS.csv`, y fórmulas (`= + - @`) neutralizadas.
- **No hace una consulta por fila**: se recorre por bloques de 500 con `lazy()` (respeta `with()`); antes `cursor()` ignoraba el eager loading (N+1 en usuarios, jugadores, comercios, KYC, jugadores externos, auditoría y reportes de Bingo) y en MySQL cargaba todo el resultado en memoria. El export de usuarios cuenta los permisos individuales con `withCount` en vez de una consulta por usuario. El orden pasa a ser «más recientes primero» por id.

## Permisos
`users.export`, `wallet.movements.export` y `commerces.export` (además de los que ya existían: `audit.export`, `external-players.export`, `kyc.manage`). La migración `2027_01_17_000001` los concede a quien ya tenía el `.view` correspondiente (por rol o directo), así que nadie pierde el export; ahora se puede quitar sin quitar la vista. Las rutas exigen el permiso `.view` **y** el `.export`.

## Exports grandes en cola
El export de movimientos de billetera, si supera `EXPORTS_SYNC_MAX_ROWS` (20 000), no se genera en la petición: se encola (`GenerateWalletMovementsExportJob`, cola `EXPORTS_QUEUE`, 1 intento, hasta `EXPORTS_QUEUED_MAX_ROWS`=1 000 000 filas), la persona recibe la notificación «Exportación en cola» y, al terminar, «Exportación lista» con un enlace **firmado** (`/exports/{id}/download`, caduca en 24 h, solo para quien lo pidió, 410 si ya no existe). El archivo vive en `storage/app/exports` y se borra al caducar.

## Mantenimiento
`exports:prune` (diario 04:20): borra archivos caducados o huérfanos (`EXPORTS_FILES_HOURS`=48), marca como fallidas las exportaciones que quedaron en cola/ejecución más de un día y poda el registro.

## Métricas
Negocio › Exportaciones (`GET /admin/exports/overview`, permiso `audit.view`, es un registro de accesos): por tipo (cantidad, filas, duración media y máxima, cortadas, fallidas), quién más exporta, las últimas 50 y los bloqueos por frecuencia de los últimos 7 días.

## Despliegue
- Migración `2027_01_17_000001` (tabla `export_logs` + permisos).
- Reiniciar workers (el job nuevo). El scheduler ya corre `exports:prune`.
- Variables opcionales en `.env.prod`: ver `EXPORTS_*` en `.env.prod.example`.
- Los usuarios sin `*.export` ven un 403 al pulsar Exportar; si lo prefieres, el botón se puede ocultar con el permiso.
