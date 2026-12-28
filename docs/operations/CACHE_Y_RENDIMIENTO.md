# Caché y rendimiento

## Fuentes externas (tasas de cambio)
`App\Support\Cache\ResilientCache` envuelve `ExchangeRateApiService` y `BcvExchangeRateService`:
- Un solo proceso consulta la fuente (candado de 15 s); el resto sirve el **último valor bueno** en vez de esperar el timeout (5 s, o hasta 16 s con BCV + respaldo).
- Si la fuente falla, el fallo se recuerda `PERF_EXTERNAL_FAIL_BACKOFF` (30 s) y no se reintenta en cada petición. Antes, con el proveedor caído, cada petición esperaba el timeout y 50 peticiones agotaban `pm.max_children`.
- La reserva dura `PERF_EXTERNAL_STALE_SECONDS` (6 h).

## Insignias del menú
Los conteos de pendientes (billetera, pagos de Bingo, USDT, palabras de Stop) se cachean `PERF_BADGE_CACHE_SECONDS` (10 s; 0 = sin caché). Antes se contaban 4–5 veces por página de administración (la de billetera, dos). Una aprobación puede tardar hasta 10 s en descontarse del número.

## Rol activo por petición
`RoleUserService::getActiveUserRolePrefix()` se resuelve una vez por petición (`PERF_MEMOIZE_ROLES`; antes 5 consultas `role_user` + 5 `roles` por página). Se apaga en las pruebas.

## Redis de caché separado
`docker-compose.prod.yml` incluye `redis-cache` (política `volatile-lru`, 256 MB, `REDIS_CACHE_MAXMEMORY`). Se activa con `REDIS_CACHE_HOST=redis-cache` en `.env.prod`; sin la variable la caché sigue en `redis`.
- `redis` (colas, sesiones, candados) mantiene `noeviction`: una caché que crece ya no puede dejarlo sin espacio.
- `volatile-lru` expulsa solo claves con caducidad; cursores y `Cache::forever` no se tocan. La instancia tiene persistencia AOF.
- Los candados siguen en `redis` (`REDIS_CACHE_LOCK_CONNECTION=default`).
- Para migrar: añadir la variable, `docker compose up -d redis-cache` y reiniciar la app y los workers. La caché arranca fría (se rellena sola).

## Frontend
Apexcharts (~250 KB gzip) y el editor de texto enriquecido (~115 KB gzip) se cargan con `defineAsyncComponent`: ya no bloquean el arranque de la página. Siguen en su propio chunk.

## Vigilancia
Negocio › Rendimiento (`GET /admin/performance/overview`, `audit.view`):
- % de aciertos de caché por día (**muestreado**: 1 de cada `PERF_CACHE_SAMPLE_EVERY`=20 lecturas, ponderado), valores de reserva servidos y fallos de fuentes externas.
- Memoria de Redis (principal y de caché): usada, tope, % y claves; se marca en rojo por encima de 70 %.

## Otros
- `WalletFraudService::checkDoubleSubmit` usa `Cache::add` (atómico): `has()+put()` dejaba pasar dos envíos simultáneos.
- No se hizo (decisión): `ETag` en catálogos JSON y reducir el HTML de la barra lateral; se medirán con los contadores antes de tocarlos.

## Despliegue
Sin migraciones. Variables opcionales: `REDIS_CACHE_HOST`, `REDIS_CACHE_MAXMEMORY`, `PERF_BADGE_CACHE_SECONDS`, `PERF_EXTERNAL_FAIL_BACKOFF`, `PERF_EXTERNAL_STALE_SECONDS`, `PERF_MEMOIZE_ROLES`, `PERF_CACHE_SAMPLE_EVERY`.
