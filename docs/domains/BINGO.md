# Dominio Bingo

## Propósito

Este dominio contiene las reglas y servicios del juego Bingo: salas, cartones, rondas, sorteos, patrones, participación, pagos, premios y operaciones relacionadas.

## Ubicación y organización

El código está bajo `backend/app/Domains/Games/Bingo/`. La estructura real se organiza por responsabilidad e incluye:
- `Models/`: modelos del dominio;
- `Services/`: reglas de negocio y casos de uso;
- `Repositories/`: acceso a datos;
- `Contracts/`: contratos;
- `DTOs/`: transferencia de datos;
- `Events/`: eventos;
- `Jobs/`: trabajo asíncrono;
- `Policies/`: autorización por recurso;
- `StateMachine/` y `ValueObjects/`: estados y conceptos del dominio.

Los controladores HTTP se encuentran fuera del dominio, en `backend/app/Http/Controllers/Games/Bingo/`; las rutas se cargan desde `backend/routes/modules/games/bingo.php` y el índice principal `backend/routes/web.php`.

## Flujo funcional

1. Se crea/configura una sala y sus rondas.
2. Los participantes se incorporan y compran o reciben cartones según su modalidad.
3. Los pagos y lotes determinan la elegibilidad de los cartones.
4. El sorteo emite números y eventos de actualización en tiempo real.
5. La verificación de patrones determina ganadores dentro de la ronda correspondiente.
6. Los premios se procesan con los servicios financieros compartidos y jobs; los estados retenidos/disputados necesitan conciliación.
7. Reembolsos y recuperaciones se procesan mediante colas específicas.

## Invariantes críticas

- La elegibilidad depende del lote y de los pagos asociados, no solo del estado visible del cartón.
- El sorteo y la reclamación deben quedar aislados por ronda.
- La autorización de una sala requiere permiso y Policy/validación de pertenencia donde corresponda.
- El beneficiario del premio se resuelve desde la participación/pago del cartón, no desde el vendedor que registró la venta.
- Los reintentos deben ser idempotentes; los estados ambiguos pasan a revisión manual.
- La UI no sustituye controles del backend.

## Documentación relacionada

- [Arquitectura general](../architecture/OVERVIEW.md)
- [Autenticación específica de Bingo](../security/BINGO_AUTHENTICATION.md)
- [Pagos y premios](../payments/PAYMENTS_AND_PRIZES.md)
- [Preparación para lanzamiento](../guides/RELEASE_READINESS.md)

Este documento reemplaza el antiguo checklist de migración del dominio, que describía como pendientes directorios y capas que ya existen en la estructura actual.
## Bingo En Vivo (presentador)

Al crear una sala se elige **Sorteo**: *Automático* (el sistema canta una bola cada `time_chip` segundos) o *En Vivo* (`draw_pacing = HOST`).

- **Quién presenta:** el anfitrión (`host_user_id`) o, si no hay, el creador de la sala; también un admin. Entra por la consola `/bingo-presenter/{sala}` (botón del micrófono en el resumen de salas).
- **Bolas sorteadas a mano:** el presentador sortea físicamente (bolillero) y marca en el tablero la bola que salió; tras confirmarla, el servidor la **valida** (rango de la variante, no repetida, una pendiente a la vez), la **audita** (`presenter_ball` en `bingo_room_audits`, con quién y cuándo) y la emite a todos a la vez (`BingoNumberCalled`). Existe un botón secundario "Sortear con el sistema" (CSPRNG). Detección de ganadores, premios, jackpot y cierre son los mismos del modo automático.
- **Confianza:** con bolas manuales el resultado depende del presentador; la mitigación es la trazabilidad (auditoría y repetición del sorteo) y que presente el anfitrión/creador de la sala o un admin. Si se equivoca al cantar, puede **deshacer la última bola** (`POST /bingo-presenter/{sala}/undo`, botón «Deshacer bola N» de la consola) mientras la ronda no tenga ganador: el worker la borra entre bolas, la quita del tablero de todos (`BingoNumberUndone`), la audita (`presenter_undo`, con quién) y queda libre para darla de nuevo o dar otra. Con premios ya generados no hay vuelta atrás (se corrige anulando el sorteo desde administración). Solo se deshace la última bola, cuantas veces haga falta; un jugador que estuviera desconectado en ese instante verá la bola hasta recargar la pantalla.
- **Jugadores en vivo:** reciben cada bola por el canal de la sala; la pantalla de juego muestra la pausa del presentador y sus avisos de texto (`BingoPresenterUpdated`).
- **Protecciones:** mínimo entre bolas (`bingo.host_min_gap_seconds`); la pausa descarta la bola pendiente. Por defecto la sala **espera indefinidamente** al presentador (`bingo.host_idle_auto_seconds = 0`): que el sistema sortee solo contradiría lo que se ve en cámara. Con un valor > 0 el servidor retoma el sorteo automático tras ese tiempo sin respuesta.
- **Transmisión (audio/video):** el presentador emite en YouTube, Twitch o Vimeo y pega el enlace en el formulario de la sala o, en vivo, en su consola (`live_stream_url`). Solo se aceptan enlaces reconocibles de esas plataformas (`BingoLiveStream`): se guardan en forma canónica y se incrustan con un host fijo, y la CSP limita `frame-src` a `youtube-nocookie.com`, `player.twitch.tv` y `player.vimeo.com`. Los jugadores ven el reproductor en la pantalla de juego y se actualiza al instante si el presentador lo cambia o lo quita. No se admiten URLs arbitrarias ni canales `@usuario/live` de YouTube (hay que pegar el enlace del directo).
- **Salas automáticas:** la plantilla automática tiene el mismo selector *Sorteo* y el enlace de transmisión; las salas que genera heredan `draw_pacing` y `live_stream_url`. El presentador es el anfitrión de la plantilla o, si no hay, el creador.
- **Fuera de alcance:** transmisión de audio/video propia dentro de la plataforma (WebRTC con un proveedor tipo LiveKit; requiere elegir proveedor y costo de infraestructura) y deshacer una bola.

## Cartones especiales (dorados)

- La sala los habilita con `allow_special_card` y fija el tope **por jugador y sala** en `max_special_cards` (1–5).
- El jugador elige en la compra cuántos de sus cartones son dorados (`special_count` en `player-buy`). Validaciones: la sala los permite, `special_count <= card_count` y no supera el tope (suma lo ya comprado). Códigos: `BINGO_CARD_SPECIAL_NOT_ALLOWED`, `BINGO_CARD_SPECIAL_EXCEED_COUNT`, `BINGO_CARD_SPECIAL_EXCEED_LIMIT`.
- Precio: base + recargo de plataforma `bingo.special_card_surcharge_pct` (env `BINGO_SPECIAL_CARD_SURCHARGE_PCT`, 25 % por defecto). `/player-card-price` expone `allow_special_card`, `max_special_cards` y `special_card_price`.
- El recargo entra como parte de la venta: se reparte con el mismo desglose (RKE, comisiones, pozo) y se conserva en `bingo_card_lots.sale_amount`.
- **No cambia las probabilidades ni los premios.** Es presentación y utilidad: borde dorado, insignia y radar "faltan N" en la pantalla de juego y en "Mis cartones". Se guarda en `bingo_cards.is_special`.
- Fuera de alcance: la venta POS (vendedor) no ofrece cartones especiales.

### Corrección asociada: importe del lote

`sale_amount` del lote ahora guarda el importe realmente cobrado (`totalSaleAmount`), incluidos los recargos de cartón personalizado y especial. Antes guardaba `cantidad × precio base`, así que un reembolso por sala cancelada devolvía de menos.

## Valor del jugador (LTV) e intentos de compra fallidos

- `bingo_room_users`: `amount_spent_usd` (gasto con billetera en la sala, neto de reembolsos), `prize_won_usd` (premios generados a sus cartones; no demo ni externos), `first_purchase_at`, `last_purchase_at`. `users.first_purchase_at` guarda la primera compra en cualquier sala.
- Se actualizan al vender (solo canal `wallet`), al reembolsar un lote (resta el gasto, mínimo 0) y al registrar un premio. Son métricas: si fallan no interrumpen la venta.
- Backfill: el gasto sale de los lotes ACTIVOS `seller_type = USER` (los anteriores al #156 no incluyen recargos); el premio, de `bingo_card_prizes` no cancelados. `prize_won_usd` es premio *generado*, no necesariamente cobrado, y no se descuenta si el sorteo se anula.
- `bingo_purchase_attempts`: cada compra rechazada del jugador (`error_code`, cantidades y, si se conocen, importe y saldo). Permite medir venta perdida por saldo insuficiente, precio cambiado, duplicada, sala llena o cerrada.
### Detalle de recargos por lote (métricas)

`bingo_card_lots` guarda, por venta: `custom_count`, `moved_free_space_count`, `special_count`, `custom_surcharge_amount` (personalizar + mover la libre) y `special_surcharge_amount`, en la moneda del lote. `sale_amount` sigue siendo el total cobrado. Los lotes anteriores solo tienen las cantidades (backfill desde `bingo_cards`); sus recargos quedan en 0 porque no se guardaron.

`GET /bingo-rooms/{room}/cards/custom-stats` ahora devuelve además `special`, `special_pct`, `moved_free_space`, `custom_surcharge_usd`, `special_surcharge_usd` y `surcharge_total_usd` (lotes ACTIVE, convertidos con la tasa de cada lote).

## Métricas de venta: flujo de consultas (endpoint → vista)

Regla del proyecto: **todo dato que se guarda para métricas debe tener su endpoint y su vista.** Mapa actual:

| Dato | Endpoint | Vista |
|---|---|---|
| Cartones personalizados/dorados y recargos por lote (`bingo_card_lots`, `bingo_cards.is_special`) | `GET /bingo-rooms/{room}/cards/custom-stats` | Sala → pestaña **Métricas** → «Cartones y recargos» |
| LTV del jugador en la sala (`bingo_room_users.amount_spent_usd`, `prize_won_usd`, fechas) | `GET /bingo-rooms/{room}/players/metrics` | Sala → Métricas → «Jugadores» (resumen, nuevos vs recurrentes, top 20) |
| Compras rechazadas (`bingo_purchase_attempts`) | `GET /bingo-rooms/{room}/purchase-attempts` | Sala → Métricas → «Compras rechazadas» (por motivo, jugadores y recuperados) |
| Embudo: visitas al lobby (`bingo_room_visits`) y conversión a compra | `GET /bingo-rooms/{room}/funnel` (`funnel`) | Sala → Métricas → «Embudo de la sala» (por origen, tiempo hasta la 1.ª compra) |
| Canal (`web`/`mobile`/`pos`) e IP de la compra (`bingo_card_lots.channel`, `purchase_ip`) | `GET /bingo-rooms/{room}/funnel` (`channels`) | Sala → Métricas → «Canal de compra» (+ aviso de IPs compartidas) |
| LTV global y ventas perdidas | `GET /bingo/player-metrics-data?from=&to=` (solo `games.manage`) | Menú Bingo → **Jugadores y ventas perdidas** (`/bingo/player-metrics`) |
| Resumen final de la sala (ocupación, ticket medio, bono, reembolsos, recargos, nuevos vs recurrentes) en `bingo_room_stats` | `GET /bingo-rooms/{room}/stats` (404 hasta que la sala cierra) | Sala → Métricas → «Resumen final de la sala» |
| Métricas En Vivo (bolas manuales, pausas, tiempo en pausa, avisos) en `bingo_room_stats` | `GET /bingo-rooms/{room}/stats` | Sala → Métricas → «Sorteo En Vivo» |
| Agregado de salas cerradas en un rango (`rooms`) | `GET /bingo/player-metrics-data?from=&to=` | Jugadores y ventas perdidas → «Salas cerradas en el rango» |
| Cuasi-ganadores: jugadores a 1 ficha de ganar al declararse el ganador (`bingo_round_near_winners`) | `GET /bingo-rooms/{room}/near-wins` | Sala → Métricas → «Cuasi-ganadores» |
| Tiempo hasta el pago de premios y premios sin pagar (`bingo_card_prizes.created_at → claimed_at`, `prize_status`) | `GET /bingo-rooms/{room}/prize-payouts` | Sala → Métricas → «Pago de premios» |
| Cuasi-ganadores y pago de premios en un rango (`near_wins`, `payouts`) | `GET /bingo/player-metrics-data?from=&to=` | Jugadores y ventas perdidas → «Cuasi-ganadores y pago de premios» |
| Cambios de configuración con valores antes/después (`bingo_room_audits`, evento `config_changed`) | `GET /bingo-rooms/{room}/config-changes` (+ `config_changes` global) | Sala → Métricas → «Cambios de configuración»; línea de tiempo de la sala |
| Límites de gasto y autoexclusión del jugador (`player_gaming_limits`) | `GET /bingo/responsible-gaming/data` (jugador); `responsible_gaming` en `GET /bingo/player-metrics-data` (admin) | Menú Bingo → **Juego responsable** (jugador); «Juego responsable y cambios de configuración» (admin) |
| Compras frenadas por límite/autoexclusión (`bingo_purchase_attempts`: `BINGO_SPENDING_LIMIT_EXCEEDED`, `BINGO_SELF_EXCLUDED`) | `GET /bingo-rooms/{room}/purchase-attempts` | Sala → Métricas → «Compras rechazadas» |

Notas:
- Las salas validan la policy `view`; el reporte global es solo administración. Solo se expone el `username` del jugador, nunca teléfono ni email.
- «Neto» = gasto − premios generados (antes de comisiones). «Recuperados» = jugadores con una compra rechazada que luego compraron en esa sala.
- Los intentos no guardan la moneda, por eso no se suman importes: se reportan conteos.
- Código: `BingoPlayerMetricsController`, `RoomMetricsPanel.vue`, `PlayerMetrics.vue`, `useBingoRoomMetrics.ts`.

### Embudo y canal de compra

- Cada jugador que abre el lobby de una sala queda en `bingo_room_visits` (una fila por jugador y sala: primera/última visita, nº de visitas y origen de la **primera** visita). El origen llega en `?src=` (`lobby`, `code`, `invitation`, `notification`); cualquier otro valor cuenta como `direct`. La conversión se mide contra `bingo_room_users` (compró o no), sin duplicar el dato.
- El lote guarda `channel` (`web`/`mobile` según el navegador, `pos` en ventas de vendedor/comercio) y `purchase_ip`. Los lotes anteriores quedan en `NULL` («sin dato»).
- Antifraude: se cuentan IPs desde las que compraron 3+ jugadores distintos. Por sala solo se muestra el conteo; el reporte global (solo administración) lista las IPs **enmascaradas** (`a.b.c.x`). Es una señal a revisar, no una prueba de fraude.
- Las visitas empiezan a registrarse desde este cambio; no hay historial anterior.

### Estadísticas ampliadas por sala y métricas En Vivo

- `BingoRoomStatsAggregator` calcula la foto **al cerrar la sala** (`bingo_room_stats`): capacidad (`max_cards_to_start`), ocupación %, compradores, nuevos/recurrentes (compara `users.first_purchase_at` con `bingo_room_users.first_purchase_at`), ticket medio (por lote ACTIVE), bono usado, reembolsado (lotes REFUNDED) y recargos.
- En Vivo se deriva de `bingo_room_audits`: eventos `presenter_paused`, `presenter_resumed` y `presenter_announce` (solo se auditan transiciones reales). `paused_seconds` empareja cada pausa con su reanudación; una pausa abierta se cierra en la hora del último sorteo. `host_balls` = bolas cantadas manualmente por el presentador. `undone_balls` = bolas que deshizo (evento `presenter_undo`); aparece en el resumen de En Vivo del reporte de métricas y en el detalle de cada sala.
- Las salas cerradas antes de este cambio quedan con estas columnas en `NULL`.
- No disponible: espectadores del stream (el embed es externo) ni pico de jugadores simultáneos (no se guarda el dato).

### Cuasi-ganadores y tiempo de pago

- **Cuasi-ganador:** al declararse el ganador de una ronda, `BingoDrawService::detectWinnerAndEnd` ya recorre todos los cartones activos; los que tienen exactamente **1** casilla del patrón sin cantar (contando la libre) se guardan en `bingo_round_near_winners` (un registro por jugador y ronda: cartones cercanos, fichas cantadas, nº de cartones ganadores). Quien ganó la ronda no se cuenta. El registro nunca bloquea el cierre de la ronda (try/catch). No se registra en el reclamo manual «¡BINGO!» ni en rondas anteriores a este cambio.
- **«Volvieron a comprar»:** cuasi-ganadores con una compra posterior a quedar cerca (`bingo_room_users.last_purchase_at`). Es una señal de retención, no una causalidad.
- **Tiempo de pago:** no hay columna nueva; es `claimed_at − created_at` del premio (segundos) solo de premios `claimed`. Los premios `waiting/processing/suspended/disputed` se listan (los 10 más antiguos, solo `username`) como alerta de premios atascados.

### Auditoría de configuración y juego responsable

- **Config antes/después:** `BingoRoomCrudService::saveRoomTransact` toma una foto de la configuración (y del bote) antes de guardar y registra `config_changed` con `changes: {campo: {from, to}}` y `had_sales` (si ya había cartones vendidos). Los números se comparan por valor (`10.00` = `10`); `access_code` y `room_password` se auditan como «cambió» sin guardar su valor. No se registra la creación ni cambios de rondas/precios de cartón (tablas aparte).
- **Venta del punto de venta con límite:** `POST /bingo-card/{sala}/generate` lleva el límite `bingo-pos-sale` (60 por minuto por vendedor y sala; 429 al pasarlo). Un vendedor atendiendo fila no lo alcanza; un script o un cliente desbocado sí.
- **Código retirado:** `DrawNumberEvent` (emitía en el canal público `draw-room`, sin uso) y `BingoTestingController` (sin ruta) se eliminaron.
- **Un gasto a la vez:** `ResponsibleGamingService::withSpendingLock` serializa por jugador la comprobación del límite y el cobro (Bingo y Trivia comparten el candado `responsible-gaming:spend:{usuario}`); si otro gasto suyo no termina en `bingo.responsible_gaming_lock_wait_seconds` (10 s) la compra se rechaza con 409 `BINGO_CARD_PURCHASE_IN_PROGRESS`. Antes, compras en paralelo (dos salas o pestañas) pasaban la comprobación a la vez y juntas superaban el tope.
- **Compra idempotente:** `POST /bingo/game-rooms/{sala}/player-buy` acepta la cabecera `Idempotency-Key` (UUID por intento; la envía la pantalla de compra). Con la misma clave y el mismo contenido, un reintento (p. ej. respuesta perdida por un corte de red) devuelve el resultado del primer intento (`Idempotent-Replay: true`) sin cobrar de nuevo; en curso → 409; misma clave con otro contenido → 422. Solo se guardan respuestas exitosas (10 min). Complementa la huella de 5 s contra doble clic, que sigue activa. Sin la cabecera todo funciona como antes.
- **Límites compartidos con Trivia:** el tope de gasto y la autoexclusión son uno solo por jugador; el gasto del periodo suma Bingo y Trivia (ver `TRIVIA_METRICAS.md`, «Juego responsable»).
- **Límites del jugador:** `ResponsibleGamingService` guarda límites diario/semanal/mensual (USD, periodos calendario) y autoexclusión en `player_gaming_limits`. El gasto sale de los lotes de compra directa vigentes (`seller_type = USER`); las salas DEMO no cuentan. **Bajar** un límite rige ya; **subirlo o quitarlo** queda en `pending_limits` y rige a las 24 h. La autoexclusión (1/7/30/90/180/365 días) solo se amplía.
- **Control en la compra:** `executePlayerBuy` valida `gasto del periodo + esta compra ≤ límite` antes de cobrar. Si falla devuelve 422 `BINGO_SPENDING_LIMIT_EXCEEDED` (403 `BINGO_SELF_EXCLUDED` si está excluido) y queda como compra rechazada, así que aparece en «Compras rechazadas». No aplica a ventas de vendedor/comercio (POS).
- **Admin:** solo conteos (jugadores con límites, autoexcluidos ahora y en el rango, compras frenadas); nunca se muestran los montos de límite de un jugador concreto.

## Avisos en vivo: qué sale en el acto y qué por cola

Los avisos del **sorteo** (`BingoNumberCalled`, `BingoGameStarted`, `BingoWinnerDeclared`, `BingoGameEnded`, `BingoPlayersProgress`, `BingoRoundStarting`, `BingoNumberUndone`, presentador) siguen saliendo **en el acto** desde el worker `queue-bingo-draw` con `broadcastReliably` (reintentos 1-2-4-8-15 s): el orden y la entrega importan más que liberar al worker.

Los avisos **de apoyo** salen por la cola `bingo-events` (trait `BroadcastsOnBingoQueue`, 3 intentos, backoff 1-3 s): `BingoRoomUpdated` (bote/jugadores), `BingoPlayerRoomCardsUpdated`, `BingoLobbyRoomChanged`, `RoomTimeSync`, `BingoCardSold` y `BingoReaction`.

- **Orden:** los atiende UN solo worker (`queue-bingo-events`, `--sleep=0.1`; FIFO). No subas sus réplicas. El worker general la atiende en primer lugar solo como respaldo si ese cae.
- **Antes:** `BingoRoomUpdated` y compañía competían con el resto de jobs en `default` (una ráfaga de compras retrasaba otros jobs), y `BingoCardSold`/`BingoReaction` esperaban a Reverb dentro de la petición HTTP.
- **Volver a síncrono sin tocar código:** `BINGO_BROADCAST_QUEUED=false` en `.env.prod`.
- Tras desplegar: `docker compose up -d queue queue-bingo-events`.

### Compra ya cobrada vs. tiempo real caído

En la compra del jugador (`playerBuyFromGameRooms`) los avisos post-commit (`BingoRoomUpdated`, `BingoPlayerRoomCardsUpdated`, `BingoCardSold`) son *best-effort*: si fallan se registra un warning y la compra responde 200 (el dinero ya se cobró y los cartones existen). Antes un fallo de Reverb devolvía 500 a quien ya había pagado.

### Reacciones

Además del enfriamiento de 2 s por jugador, cada sala emite como máximo `BINGO_REACTIONS_MAX_PER_SECOND` (20) reacciones por segundo; el exceso se descarta sin error (es solo adorno visual).

### Resincronización (`draw-state`)

La ronda activa se comparte `BINGO_DRAW_STATE_ROUND_CACHE_SECONDS` (2 s) entre los clientes que resincronizan (tras una caída de Reverb reconectan todos a la vez) y se invalida al cerrar una ronda. `status` de la sala se sigue leyendo fresco a propósito.

### Capacidad de workers de sorteo

`bingo:draw-capacity` estima la memoria con 80 MB de base por worker + ~4 KB por cartón de cada sala en el pico (medido: 10 000 cartones cargados = 36 MB solo de matrices, 91 ms de detección por ficha y 102 ms de carga; holgado frente a fichas de 5 s).

### Reintento de premios

`bingo:retry-failed-prize-payouts` obtiene intentos fallidos y último fallo de cada lote de 50 premios con **una** consulta agrupada (antes eran 2 por premio).

## Auditoría de consultas (rendimiento)

Se midieron las consultas de las peticiones de Bingo, Trivia y Stop (recuento por ruta con las pruebas) y los crons con 30 000 salas:

- **Sin N+1** en ninguna ruta de juego; las rutas calientes son magras (respuesta de Stop ~6 consultas, de Trivia ~5, compra de Bingo ~45 de las que la mayoría son escrituras necesarias).
- **Crons de Bingo por minuto** (`start-pending-draws`, `check:expired-bingo-rooms`, capacidad): ~1,5 ms con 30 000 salas; los índices (`status_id`, `unix_date`) los cubren. No hacen falta cambios.
- **Venta de cartones:** al acumular la venta del creador (`RoomMetricsService`), ocho `UPDATE` seguidos sobre la misma fila (dentro de la transacción de la compra) pasaron a **una sola sentencia atómica** (`incrementEach`); igual en `BingoCreatorSaleRepository::updateOrCreateSale` (5 → 1). Menos viajes a la base y menos tiempo con la fila bloqueada.

## Sorteo verificable (compromiso + revelación)

- Al elegir la primera ficha de cada ronda se genera una semilla secreta (32 bytes) y se guarda **su sha256** en `bingo_rounds.draw_commitment` (visible en `GET bingo-rooms/{room}/draw/replay`, bloque `fairness`, desde que empieza la ronda).
- Cada ficha sale así: intento `a` → primeros 8 bytes de `HMAC-SHA256(semilla, "pick:" + a)` como entero sin signo, módulo la cantidad de fichas que faltan (en orden ascendente). El intento se guarda en `bingo_draws.pick_attempt`; "deshacer" gasta un intento, así que la ficha siguiente es distinta.
- Al terminar la ronda (`status = FINISHED`) la semilla se revela (`draw_seed`) y la respuesta incluye `seed`, `commitment_valid`, `verified`, `manual` y `mismatched`. Cualquiera puede comprobar `sha256(seed) == commitment` y recalcular las fichas.
- Las fichas dadas **a mano por el presentador** no se derivan (`pick_attempt` null) y se cuentan en `manual`. Una ficha alterada se cuenta en `mismatched` sin contaminar las demás.
- La semilla vive en la caché hasta que termina la ronda (no en la base): quien solo lee la base no conoce las fichas futuras, el motivo por el que la secuencia no se pregenera. Si la caché la pierde a mitad de ronda, el sorteo sigue con `random_int` y esas fichas quedan como no verificables (aviso en el log).
- Límite conocido: quien controle el servidor (caché) durante la ronda conoce la semilla. El esquema prueba que el orden no cambió *después* de comprometerse, no elimina la confianza en el operador.

## Sorteos en vivo (retraso de inicio y capacidad)

- `BingoStartStats` guarda por día cuántas salas empezaron, el retraso medio y máximo entre la hora programada y la primera ficha, y cuántas pasaron de 15 s y 60 s. Con más de `BINGO_START_DELAY_ALERT_SECONDS` (30) se deja un `Log::error` (llega a Sentry/Slack/Telegram) con la pista de revisar `bingo:draw-capacity`.
- Negocio › Sorteos en vivo (`GET /admin/bingo-live-ops/overview`, `audit.view`): salas en curso, salas que empiezan en 15 min, workers (`BINGO_DRAW_WORKERS`), aviso si hay más salas que workers y la tabla de 14 días. Solo números.
- Cada sorteo en vivo sigue ocupando un worker (duerme entre fichas). Un proceso que lleve varias salas con temporizadores queda como trabajo futuro: cambia el modelo de colas y conviene hacerlo con la métrica anterior en producción.

## Recordatorio de inicio, narración, liga y racha

- `bingo:notify-starting-soon` (cada minuto) avisa **una vez** a quien tiene cartones activos en una sala que empieza en `BINGO_START_REMINDER_MINUTES` (10; 0 = apagado). Tipo `BINGO_STARTING_SOON`: notificación en la app, Web Push y Telegram (si están enlazados) y el jugador puede silenciarlo en sus preferencias.
- Narración opcional de la ficha cantada con la voz del navegador (botón en la cabecera del juego; se recuerda en `localStorage`; respeta el silencio y el volumen).
- Liga semanal (`/bingo/league`, datos en `/bingo/league/data`): top 20 de la semana (lunes a hoy) por salas ganadas y, a igualdad, jugadas; solo `username` y conteos. La racha cuenta días seguidos (hasta hoy o ayer) con alguna sala jugada. Sin premios propios.

## Venta del punto de venta idempotente (base de datos)

- El POS envía una cabecera `Idempotency-Key` (el cliente genera un UUID por intento y lo **reutiliza al reintentar la misma venta**; si el formulario cambia, genera otra). También se acepta `idempotency_key` en el cuerpo.
- `bingo_sale_idempotency` (única por vendedor + hash de la clave) se reserva `PROCESSING` antes de vender y pasa a `DONE` **dentro de la transacción de la venta**, guardando la respuesta: "vendida" y "marcada" son atómicas.
- Mismo intento repetido → devuelve la respuesta de la venta ya hecha (sin cobrar ni crear cartones; contador `sale_replays` en Negocio › Sorteos en vivo). Misma clave con otra venta → 422 `BINGO_CARD_IDEMPOTENCY_KEY_REUSED`. Venta fallida → la reserva se borra y el reintento se vende. Reserva `PROCESSING` abandonada (proceso caído) más vieja que `BINGO_SALE_IDEMPOTENCY_STALE_SECONDS` (60) → se retoma.
- Sin cabecera (clientes antiguos) se mantiene el rechazo por caché de 8 s. `bingo:prune-sale-idempotency` (04:30) borra las claves de más de `BINGO_SALE_IDEMPOTENCY_KEEP_DAYS` (2) días.

## Sorteo por pasos (varias salas por worker)

- Por defecto cada sorteo ocupa un worker de `bingo-draw` de principio a fin (`BINGO_DRAW_MODE=worker`).
- Con `BINGO_DRAW_MODE=stepped`, las salas de ritmo **automático** cantan **una ficha por paso**: el job devuelve el worker y se vuelve a encolar con el intervalo de la sala (`delay`), así 3 workers atienden muchas salas. Es compatible con la retoma por caída: el estado vive en `bingo_draws`.
- Garantías: un paso nunca canta antes de que pase el intervalo desde la última ficha (si el cron encola un job de más, este espera lo que falte); el candado de la sala se suelta entre pasos y el latido se conserva; la unicidad del job (`ShouldBeUniqueUntilProcessing`) evita pasos duplicados.
- Costo: más consultas por ficha (se recargan los cartones en cada paso, hoy cada 5 fichas). Las salas con presentador en vivo siguen reteniendo un worker (esperan su señal).
- Cómo activarlo: poner `BINGO_DRAW_MODE=stepped` en `.env.prod`, reiniciar los workers y vigilar Negocio › Sorteos en vivo (retraso de inicio) durante unas salas. Para volver atrás, `worker`; las salas en curso se retoman solas.

## Estructura del código (servicios divididos)

- `BingoDrawService` (2116 → ~760 líneas) es el motor: candado, latido y bucle de fichas. Delega en `BingoRoundStarter` (elige/crea la ronda y deja sala y ronda IN_PROGRESS), `BingoDrawPacing` (intervalo, presentador, cancelación), `BingoDrawHeartbeat`, `BingoDrawFairness`, `BingoActiveCards` (cartones elegibles en memoria), `BingoPlayerProgressService` (progreso anonimizado), `BingoDrawOutcomeService` (ganadores tras cada ficha, cuasi-ganadores, fin de ronda), `BingoWinnerClaimer` (reclamo atómico y pago), `BingoDrawPrizeResolver` (importes) y `BingoRoundCloser` (cierre, XP, ronda siguiente). `runDraw` se reparte en fases (`closeCompletedDraw`, `resumeInterruptedDraw`, `startFreshDraw`, `drawRemainingChips`, `finishWithoutWinner`) con un `BingoDrawContext`.
- `BingoCardGenerateService` (1791 → ~550) conserva el cobro de la venta del POS; `BingoSellerCatalogService` responde países, precio, salas vendibles y contexto; `BingoPlayerCardPurchaseService` la compra con billetera y `BingoCustomCardRules` las reglas de cartones personalizados/especiales. Los métodos públicos antiguos delegan: nadie fuera cambia.
- `BingoRoomCrudService` (1947 → ~970) lleva el ciclo de vida (activar, cancelar, copiar, programar, eliminar) y el acceso; `BingoRoomWriter` escribe sala, configuración, precios y rondas; `BingoRoomEditGuard` bloquea campos con ventas; `BingoRoomAuditRecorder` audita cambios. La subclase de generación automática sigue funcionando sin cambios.

## Pendiente (decisiones)

Textos de Bingo a i18n (el frontend no tiene vue-i18n: es una decisión de todo el proyecto) y premios de la liga. `BingoRoomWriter::saveRoomTransact` y `BingoCardGenerateService::generateSale` ya se reparten en fases privadas (bloqueo de la sala, hora de inicio, auditorías; vendedor activo, ejecución con deduplicación, avisos).

Despliegue: migraciones `bingo/2027_01_19_100000` (equidad) y `bingo/2027_01_24_100000` (idempotencia de venta). Variables opcionales: `BINGO_START_DELAY_ALERT_SECONDS`, `BINGO_START_REMINDER_MINUTES`, `BINGO_DRAW_MODE`, `BINGO_SALE_IDEMPOTENCY_STALE_SECONDS`, `BINGO_SALE_IDEMPOTENCY_KEEP_DAYS`.

### Tercera ronda de división

- `RoomMetricsService::updateRoomMetricsWithCommissions` (420 líneas) quedó como orquestador sobre fases privadas: `computeSaleAmounts` (montos USD/local y bote), `creditExternalLegs` (RKE y jackpot), `accumulateMetricsByCurrency`, `recordCreatorSale` y `buildBreakdown` (el desglose que usa `BingoLotSaleReversalService`: todo monto nuevo debe agregarse ahí).
- `BingoRoomSummaryRowFormatter`: columnas HTML y banderas de permisos de la tabla de salas (antes ~330 líneas dentro de `BingoRoomContextService::resolveSummaryGameRooms`). Test: `BingoRoomSummaryRowFormatterTest`.
- `BingoReportQueryService` (`Services/Report/`): consultas, alcance por rol y mapeo de filas de los reportes; `BingoReportController` pasó de 1246 a ~400 líneas. Guarda estado por request: no registrarlo como singleton.
- `BingoCardGenerationService::generateCardsWithinTransaction` (`lockSellableRoom`, `finalizeLot`, `linkExternalPlayerCards`), `BingoCardLotRefundJob::handle` (`refundLot`, `creditRefundToWallet`) y `BingoCardPaymentReviewController::index` (cuatro consultas privadas) divididos en fases.
- Pendiente (no tocado): las páginas Vue grandes (`Game/Index.vue` ~900 líneas, `BingoCardPayments/Index.vue`); conviene dividirlas con una prueba en navegador a mano.

