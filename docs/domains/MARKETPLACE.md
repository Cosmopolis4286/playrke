# Marketplace P2P — integridad, expiración y métricas

Auditoría del marketplace (publicar → comprar → escrow → liberar). Ver también `docs/payments/MARKETPLACE_ARCHITECTURE_AUDIT.md`.

## Reglas de integridad

- **Un stock solo se publica una vez.** `ListingService::create` bloquea la fila del activo y descuenta lo ya publicado (listings `ACTIVE`/`RESERVED`). Requiere moneda activa y billetera activa del vendedor en esa moneda.
- **Consumir lo publicado está bloqueado** (`InventoryService::consume`): primero hay que cancelar el listing.
- **Comprar** (`OrderService::buy`) bloquea la fila del listing y comprueba: estado `ACTIVE`, no vencido (`expires_at`), cantidad, billetera del vendedor y que el activo siga siendo suyo y esté disponible.
- **Compras parciales:** el stock se divide; el escrow pasa a apuntar al fragmento bloqueado. Al liberar, el listing queda `ACTIVE` con la cantidad restante (o `SOLD` si se agotó). Al reembolsar, el fragmento se funde de nuevo con el stock (no se borra: el escrow lo referencia con FK).
- **Compra fallida = todo se deshace.** `MarketplacePurchaseService` orquesta orden → escrow → fondeo → bloqueo → liberación y, ante cualquier fallo, cancela/reembolsa y reabre el listing. Antes, una cuenta sin saldo dejaba listings en `RESERVED` para siempre.
- `lock()` verifica que el activo pertenezca al vendedor del escrow.
- Anti doble envío con `Cache::add` (atómico). El límite de 50 publicaciones/día cuenta en BD (antes el contador cacheado nunca subía).
- El comprador ve el `username` del vendedor, nunca su nombre real.

## Cron

| Comando | Frecuencia | Qué hace |
|---|---|---|
| `marketplace:expire` | 5 min | Expira listings vencidos; cancela/reembolsa escrows pasados de `expires_at`; libera órdenes `PENDING` abandonadas (>30 min). |
| `marketplace:reconcile-escrows` | 5 min | Solo avisa de escrows con >15 min de retraso (lo que el expirador no resolvió). |
| `marketplace:reconcile` | 15 min | Avisa de incoherencias listing/orden. |

## Endpoints y vistas

- `GET marketplace/listings/mine` (permiso `marketplace.listings.view`) — mis publicaciones, cualquier estado.
- `GET marketplace/sales/mine` (permiso `marketplace.orders.view`) — mis ventas liquidadas (total, comisión, cobrado, comprador por username).
- Vista `Marketplace/Index.vue`: pestañas Mercado / Mis publicaciones (con cancelar) / Mis ventas.
- Panel Growth › Marketplace: bloque **Salud operativa** (`health`: escrows vencidos, órdenes abandonadas, listings vencidos aún activos). Deben estar en 0 si `marketplace:expire` corre.

## Índices (migración `2027_01_12_000001`)

Con 200 000 listings, el listado público pasó de ~9 ms a ~0,4 ms con `(status, created_at)`. Otros: `(seller_id, created_at)`, `(status, expires_at)` en listings y escrows, `(buyer_id, created_at)`/`(status, created_at)` en órdenes, `(seller_id, status, created_at)` en escrows.

## Decisión pendiente (producto)

La compra liquida al instante, por lo que `dispute`/`resolve` del escrow no tienen ruta de usuario. Si se quiere disputa del comprador hace falta un periodo de retención antes de liberar.
