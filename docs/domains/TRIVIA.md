# Sistema de Trivia — PlayRKE

Sistema de trivia multi-sala en tiempo real, con arquitectura multi-base de datos
(MySQL + PostgreSQL) y sincronización de estado vía Redis + Laravel Reverb/Echo.

> Este documento describe la implementación real verificada en código (auditoría
> 2026-08-31). No es una plantilla de diseño — refleja lo que existe hoy.

---

## Arquitectura

```
┌─────────────────────────────────────────────────────────┐
│           FRONTEND (Vue 3 + Inertia + TS)                │
│  Lobby.vue · WaitingRoom.vue · Play.vue · PlayResults.vue │
└─────────────────────────────────────────────────────────┘
                           │
              Inertia (HTTP) + Laravel Echo (Reverb)
                           │
┌─────────────────────────────────────────────────────────┐
│                   LARAVEL BACKEND                        │
│  RoomService · GameEngineService · ScoreService ·         │
│  PrizeDistributionService (comparte motor con Bingo)      │
└─────────────────────────────────────────────────────────┘
                           │
              ┌────────────┴────────────┐
    ┌─────────▼─────────┐    ┌──────────▼─────────┐
    │      MySQL         │    │     PostgreSQL      │
    │ (users, wallets,   │    │ pgsql_trivia:        │
    │  currencies)       │    │ rooms/games/scores)  │
    └────────────────────┘    └──────────────────────┘
              │                         │
              └────────────┬────────────┘
                   ┌────────▼────────┐
                   │      Redis       │
                   │ (estado en vivo) │
                   └──────────────────┘
```

No hay WebSocket nativo ni microservicio: el tiempo real se maneja con
Laravel Reverb (broadcasting estándar de Laravel) consumido por Echo en el
frontend. El estado en vivo de una partida vive en Redis; PostgreSQL solo
persiste al final de cada respuesta/partida.

---

## Base de Datos

Conexión `pgsql_trivia`, registrada en `config/database.php`. Las tablas
usan ULID como PK (no Snowflake — no aplica el cast `id => string` que sí
usan otros dominios del proyecto).

| Tabla | Descripción |
|-------|-------------|
| `trivia_rooms` | Salas de juego (config, entry fee, premio) |
| `trivia_games` | Partidas concretas dentro de una sala |
| `trivia_participants` | Inscripción de jugadores + estado de premio |
| `trivia_questions` | Banco de preguntas global (no por sala) |
| `trivia_answers` | Respuestas de jugadores (unique game+player+question) |
| `trivia_scores` | Puntuaciones finales por partida |
| `trivia_teams` | Equipos (modos TEAMS/DUEL) |

Las migraciones viven en `database/migrations/trivia/` y se registran
manualmente vía `TriviaServiceProvider::boot()` con `loadMigrationsFrom()`
— `artisan migrate` no las descubre solo.

---

## Flujo real (creación → pago de ganadores)

1. **Crear sala** (admin): `TriviaRoomAdminController::store()` →
   `RoomService::createRoom()`. Config incluye entry fee multidivisa,
   modelo de premio (`guaranteed`|`pool`), rake, `scheduled_at`.
2. **Publicar/programar**: `scheduled_at` + `StartScheduledTriviaRoomsCommand`
   (cron cada minuto) o inicio manual por el host.
3. **Inscripción**: `TriviaGameController::join()` → `JoinRoomAction` cobra
   la entrada vía `WalletService` (con lock) e inserta en
   `trivia_participants`.
4. **Juego en vivo**: `GameEngineService` orquesta preguntas/respuestas.
   Redis es la fuente de verdad en tiempo real; el tiempo de respuesta se
   calcula server-side (`SubmitAnswerAction::calculateResponseTime()`),
   nunca confiando en el timestamp del cliente.
   **Ciclo de cada pregunta** (`abierta → cerrada → siguiente`):
   - *Abierta*: el servidor fija `deadline_ms` (inicio + `time_per_question`
     de la sala, que manda sobre el límite propio de la pregunta). El cliente
     cuenta hacia ese vencimiento con un reloj sincronizado con el servidor
     (`serverNowMs` en props + `server_timestamp` de cada evento), así que
     recargar la página o tener el reloj local desfasado no cambia el tiempo.
   - *Cerrada (revelación)*: `GameEngineService::closeQuestion()` se dispara
     cuando responde el último participante activo
     (`closeQuestionIfEveryoneAnswered()`, también tras un *skip*) o cuando
     vence el tiempo (job `AdvanceTriviaQuestion`, fase `close`, que espera el
     plazo extendido de quien activó *extra_time*). Es idempotente, comparte
     el lock de avance y emite `trivia.question.closed` con la respuesta
     correcta y la distribución por opción. Desde ese momento las respuestas
     y power-ups de esa pregunta se rechazan con 409.
   - *Resultado oculto hasta el cierre*: responder solo devuelve la
     confirmación (`accepted`); ni la respuesta ni `play()` revelan si se
     acertó, los puntos o la opción correcta mientras la pregunta sigue
     abierta (el puntaje mostrado descuenta esa pregunta), para que nadie
     pueda pasarle la respuesta a quien aún no responde. Al cerrar, cada
     cliente pide su resultado por HTTP (`GET /trivia-game/game/{gameId}/my-result?question_id=`,
     `trivia-games.game.my-result`, límite 30/min): acierto, puntos y puntaje. Solo sirve la
     pregunta activa ya cerrada (425 si sigue abierta, 410 si es otra, 404 a quien no está
     inscrito) y el cliente lo pide con un desfase aleatorio de hasta 1,2 s y 2 reintentos.
     Antes eran hasta 1000 emisiones seguidas en un solo job (`BroadcastTriviaQuestionResults`),
     que retrasaba el avance de la pregunta y podía perder resultados al pasar su timeout.
   - *Siguiente*: tras `trivia.game.reveal_seconds` (4 s por defecto) el job
     `AdvanceTriviaQuestion` en fase `advance` envía la siguiente pregunta o
     termina la partida. Una pausa durante la revelación se reprograma al
     reanudar.
   - Recarga y resincronización: `play()` devuelve la respuesta propia ya
     registrada (`myAnswer`), la revelación en curso (`reveal`) y el puntaje;
     si el cliente detecta que no llegó un evento esperado, recarga los props,
     y una partida ya terminada redirige a resultados.
5. **Cierre**: automático al agotar preguntas o por inactividad
   (`AutoFinishStaleTriviaGamesCommand`). El ranking final se reconstruye
   desde PostgreSQL, no desde Redis. Orden: **puntuación total** (la que ve el
   jugador), y solo para desempatar, aciertos, tiempo medio, mejor racha y
   orden de inscripción.
6. **Pago de premios**: `PrizeDistributionService::distribute()` calcula
   montos y delega cada pago a `GamePrizeService` (compartido con Bingo),
   con FSM de estado (`waiting→processing→claimed`) e idempotencyKey.
   Reintentos automáticos vía `RetryFailedTriviaPrizePayoutsCommand`.

---

## Salas privadas

Una sala tiene `visibility`: `public` (listada en el lobby) o `private`.

- **El código es la invitación.** Las privadas usan un código de 8 caracteres
  (31 símbolos sin 0/O/1/I/L, ≈ 8,5·10¹¹ combinaciones) generado por
  `TriviaPrivateRoomAccess`; las públicas conservan el de 6. El enlace
  `/trivia/room/{código}/lobby` es la invitación.
- **Fuera del lobby.** `lobby()` oculta las privadas (lista, categorías,
  contadores y búsqueda por código) salvo a su anfitrión y a quien ya está
  inscrito.
- **"Tengo un código".** `POST /trivia/join-code` resuelve el código (ignora
  mayúsculas, espacios y guiones) y lleva a la sala de espera.
- **Unirse exige el código.** `POST /trivia-game/room/{id}/join` verifica el
  código de las salas privadas: el id de sala es predecible y no prueba nada.
  Entran sin código el anfitrión, los administradores y quien ya estaba dentro.
- **Anti-adivinación.** 5 códigos inválidos bloquean al usuario 15 min (también
  por la vía de unirse por id); acertar limpia el contador. Las rutas de la
  sala de espera tienen `throttle`.
- **Administración.** Crear/editar elige la visibilidad. Al volver privada una
  sala pública se emite un código nuevo (el anterior ya pudo verse en el lobby).
  El detalle de una privada muestra el enlace y el código, con copiar y
  compartir por WhatsApp/Telegram, y "Emitir código nuevo" (solo en espera)
  invalida el enlace anterior. El ajuste antiguo `settings.public_room` no hacía
  nada y se eliminó.
- **Quién crea salas.** Hoy solo administradores; que un jugador cree sus
  propias salas gratuitas es el paso siguiente.

---

## Puntaje y configuración retirada

El puntaje de una respuesta lo fija **una sola fórmula** (`TriviaAnswerScorer`): correcta = 1000 + hasta 500 según la rapidez (relativa al plazo del jugador); doble puntaje ×2 si se activó; incorrecta o tardía = 0. Las salas en vivo, el reto diario y la práctica contra bots la comparten.

Se retiraron de `config/trivia.php` claves que ningún código leía y que sugerían reglas que no existen: `game.base_points_per_question`, `time_bonus_multiplier`, `streak_bonus` (no hay bonus por racha), `default_question_count`, `default_time_per_question`, `max_players`, `max_response_time`, y los bloques `redis`, `websocket`, `rate_limits` (los límites reales están en `AppServiceProvider::RateLimiter::for('trivia-*')`), `microservice` y `features`.

El campo **puntos** de cada pregunta ya no se pide en el admin: no afectaba al puntaje. Sigue en la base (100 por defecto) y viaja en el payload de la pregunta, pero nada lo usa. La **dificultad** de la pregunta se usa para armar el reto diario, no el puntaje. Si se quisiera premiar la dificultad o las rachas, es un cambio de reglas (afecta salas con premio) y debe decidirse como producto, no como configuración.

## Prueba de carga de la ruta de respuesta

`php artisan trivia:loadtest` (solo `APP_ENV=testing`) mide el envío de respuestas con hasta 1000 jugadores y comprueba que ninguna se pierda ni se duplique. Cómo correrla, resultados y límites: `scripts/loadtest/README.md`. Con 1000 jugadores respondiendo en 1 s: 1000 de 1000 aceptadas, latencia p95 de ~108 ms, 6 consultas a Postgres y 1 a MySQL por respuesta; el techo medido (~215 resp/s) fue de la máquina de pruebas, no de la aplicación.

## Señales anti-trampa y avisos de reportes

Al terminar una partida, `TriviaIntegrityService` busca **indicios** (nunca sanciona, quita puntos ni premios: todos admiten explicaciones inocentes) y los guarda en `trivia_integrity_signals`. Se revisan con `php artisan trivia:signals`. Umbrales en `config/trivia.php` → `integrity`.

| Señal | Qué significa |
|---|---|
| `uniform_timing` | Tiempos casi idénticos pregunta tras pregunta (un script, no una persona). |
| `fast_perfect` | Todo correcto y más rápido que leer la pregunta. |
| `shared_wrong` | Dos jugadores eligieron la misma opción incorrecta que nadie más, en varias preguntas. |
| `shared_network` | Dos jugadores respondieron desde la misma red (la huella es un HMAC de la IP: la IP no se guarda). Una casa u oficina también lo produce. |
| `tab_away` | Salió de la pestaña en ≥60 % de sus preguntas **y** acertó ≥85 %. |

**`tab_away`**: el cliente cuenta cuántas veces la pestaña se oculta mientras la pregunta está abierta y cuánto tiempo (`blur_count`, `hidden_ms` en `trivia_answers`; `focusTracker.ts`). Solo cuenta con la pregunta abierta y no lee nada de la pestaña. Es la señal más débil: un aviso del móvil o cambiar de app también la produce, por eso no basta con salir: tiene que ir con aciertos casi perfectos. Un cliente que no informa (versión vieja, sin la API) queda en `null` y **no cuenta como «cero salidas»**. Un jugador que desactive el JavaScript o falsee los datos no la dispara: sirve para descuidos, no para un tramposo decidido.

**Avisos a admins**: cuando una pregunta llega a `trivia.reports.notify_at` (3) reportes sin revisar, los admins reciben **una** notificación `TRIVIA_QUESTION_REPORTED` que enlaza a `/trivia-questions/reports`. No se avisa con cada reporte, y al revisar la pregunta la cuenta vuelve a empezar. Pueden silenciarla desde sus preferencias de notificaciones. `0` la desactiva.

## Mínimo de jugadores y anfitrión

- **Mínimo para iniciar** (`TriviaRoomRules::minPlayers`, sin contar al anfitrión): 1 en salas sin premio (`trivia.game.min_players`) y 3 en salas con premio garantizado, de sponsor o pozo (`trivia.game.min_players_with_prize`, env `TRIVIA_MIN_PLAYERS_WITH_PRIZE`). Evita que un jugador (o dos cuentas de la misma persona) cobre un premio en solitario.
- **Inicio manual:** `StartGameAction` responde 422 («Se necesitan al menos N jugadores…») y la sala sigue en espera.
- **Inicio programado:** `trivia:start-scheduled-rooms` deja la sala en espera mientras no llegue al mínimo; si se completa arranca sola, y si no, `trivia:cancel-stale-rooms` la cancela y reembolsa a los 30 min.
- **El anfitrión no puede jugar su propia sala** (`JoinRoomAction` responde 403 antes de cobrar nada). Un admin que no sea el anfitrión sí puede inscribirse.
- La sala de espera muestra el mínimo (`room.minPlayers`) cuando es mayor que 1.

- **Nombres ante otros jugadores: solo `username`.** Sala de espera, `roomState`/eventos en tiempo real, marcador, resultados, historial de partidas y rivales de Battle usan `TriviaPlayerName` (`forUser()` / `sql()`), con «Jugador» si no hay username. Nunca se expone nombre y apellido a otros jugadores (un test vigila que esos archivos no lean `first_name`/`last_name`). Las vistas de administración (salas, reportes, ganadores en WinEvent) conservan el nombre completo.
- **Salir del lobby devuelve la entrada.** `RoomService::leaveRoom` (sala en espera) llama a `TriviaRoomRefundService::refundLeavingParticipant`: reembolso idempotente por cobro (`trivia_join_refund:{movimiento}`, respeta el bono), `paid_amount` queda en 0 y se avisa al jugador. Si vuelve a entrar se le cobra de nuevo. Durante la partida no se toca la inscripción. Si el reembolso falla se registra un log `critical`.
- **Código retirado:** `SubmitAnswerAction` (ruta de respuestas antigua que nadie llamaba) y sus tres excepciones propias. La ruta real es `TriviaAnswerController`. También se retiraron `GameEngineService::submitAnswer`, los eventos `AnswerSubmitted`/`ScoreUpdated` y `AnswerResultDTO`: la única ruta de respuestas es `TriviaAnswerController`.

## Pozo (`prize_model = pool`)

El pozo es lo **realmente cobrado**: la suma de `trivia_participants.paid_amount` de quienes siguen inscritos (los que abandonaron no cuentan), más el aporte de sponsor, menos el rake. La porción pagada con bono (`bonus_amount` del movimiento de entrada) no entra, porque el bono no es dinero retirable. Las entradas en una moneda distinta a la del premio no se suman (se deja un aviso en el log). Antes se usaba `entry_fee × jugadores que respondieron`, que quedaba en 0 en salas multidivisa.

## Resiliencia de colas y Redis

El ciclo de una partida depende de jobs con retraso (`AdvanceTriviaQuestion`: cerrar por tiempo y avanzar) y del estado en Redis (TTL 1 h, se renueva en cada guardado).

- **Vigilante `trivia:recover-stuck-games`** (cada minuto, `TriviaGameWatchdog`): retoma a los 15 s de pasado el momento previsto (más 5 s si hubo tiempo extra) una pregunta abierta fuera de plazo (la cierra con `reason = watchdog`) o una revelación sin avanzar (envía la siguiente o termina). Es idempotente: coincidir con el job normal no duplica nada. Antes, un job perdido dejaba la partida parada hasta que `trivia:auto-finish-stale-games` la terminaba a los 5 min con puntajes parciales.
- **Estado perdido en Redis** (reinicio, desalojo): pasados 2 min desde el inicio, `GameEngineService::finishGameFromDatabase` reconstruye un estado mínimo desde la BD y cierra la partida con los puntajes guardados (premios incluidos, idempotentes).
- **Camino caliente de las respuestas:** cada respuesta guardada suma a un contador en caché (`TriviaAnswerCounter`) y el cierre anticipado ("ya respondieron todos") solo consulta la base cuando el contador llega al total de jugadores activos (recordado 15 s); antes eran 2 consultas con `whereIn` de hasta 1000 ids y la decodificación del estado completo en cada respuesta. Si el contador se pierde, la pregunta cierra por tiempo, nunca antes. La detección de inactividad (`TriviaPauseService`) cuenta en SQL en vez de traer los ids.
- **Entradas a la sala de espera juntadas:** el primer aviso de la ventana (`TRIVIA_JOIN_COALESCE_SECONDS`, 1 s; 0 = uno por entrada) sale al instante (`trivia.player.joined`) y el resto se junta en un único `trivia.players.joined` (`PublishTriviaRoomJoins`, hasta 80 jugadores; si hay más trae `overflow` y el cliente recarga la lista). Antes 1000 entradas eran 1000 mensajes a 1000 inscritos.
- **Sondeo de la sala de espera liviano:** `GET /trivia/room/{code}/state` devuelve solo estado, fecha y `gameId` (3 consultas por índice); la lista de jugadores solo con `?players=1`. Antes cada jugador la recibía completa cada 8 s.
- **Autorización de canales en caché:** un acceso concedido a `trivia.room.*` / `trivia.game.*` se recuerda 30 s (los negados nunca) y se olvida al salir de la sala; la sala de cada partida se recuerda 1 h. Al empezar, los 1000 jugadores autorizan a la vez.
- **Cliente resistente (`useTriviaPlay`):** el envío de una respuesta se reintenta hasta 3 veces (cada 1,2 s) ante fallos de red, 429 y 5xx mientras la pregunta siga abierta; si se agotan, avisa y deja volver a tocar una opción. La respuesta "sin contestar" al vencer sale con un desfase aleatorio de hasta 0,5 s (el servidor espera 1 s antes de cerrar) y la recarga de estado (`router.reload`) con uno de hasta 2,5 s, para que 1000 clientes no pidan lo mismo a la vez; al volver a una pestaña suspendida se resincroniza y un aviso indica cuando el tiempo real está caído (al volver, se recarga el estado).
- **Teclado y accesibilidad:** las opciones se eligen con 1–4 o A–D; el lector de pantalla anuncia el tiempo restante solo en 30/20/10/5/3/2/1 s (antes leía cada segundo) y las animaciones respetan `prefers-reduced-motion`.
- **404 a quien no participa:** la página de juego, los resultados, las respuestas y los power-ups responden 404 (no 403) a quien no está inscrito, para que el estado no confirme que un id de partida existe.
- **Cola propia (por defecto):** los jobs del ciclo (cierre por tiempo y avance) van a la cola `trivia` (`config('trivia.queue')`, `TRIVIA_QUEUE`; vacío = cola por defecto) para que un atraso de otros jobs no retrase las preguntas. En producción la atiende el servicio `queue-trivia` (`TRIVIA_WORKERS` réplicas, 2 por defecto; cada réplica procesa un job a la vez) y, como respaldo, el worker general (`--queue=stop,default,trivia`); dev e híbrido la atienden con su único worker. Antes la opción nunca tuvo efecto: la clave estaba dentro de `game` y el código leía `trivia.queue`.
- **Producción:** usar Redis para cache, cola y sesiones (`CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`; ver `.env.example`) y activar persistencia en Redis (`appendonly yes`). Con cola y cache en base de datos los jobs con retraso y los locks del ciclo añaden latencia. Mantener al menos un worker en `default` (y en `trivia` si se usa) y revisar `failed_jobs`.

## Recuperación ante fallos

- **Cierre de partida atómico.** `finishGameLocked` guarda partida, scores, participantes y sala en una sola transacción de `pgsql_trivia`; el estado `finished` de Redis se escribe DESPUÉS del commit. Si algo falla queda todo abierto y el siguiente intento (job de avance, `trivia:auto-finish-stale-games`) puede cerrar la partida. Si la BD ya estaba cerrada pero el proceso cayó antes de pagar, el reintento vuelve a repartir premios (idempotente: FSM + `idempotencyKey`).
- **Inscripción cobrada sin plaza.** El cobro está en MySQL y la inscripción en PostgreSQL. Si el cobro se hizo y la inscripción no queda, `JoinRoomAction` devuelve la entrada en el acto (`trivia_join_refund:{movimiento}`, respeta la porción de bono). Un reintento posterior cobra con una clave nueva (`trivia_entry:{sala}:{jugador}:rN`), así no entra gratis reutilizando el cobro devuelto. Si el reembolso automático también falla se registra un log `critical` para revisión manual.

## Reglas de no-filtración de respuestas

- El detalle de una partida (`GET /trivia/games/{id}`) solo muestra las preguntas ya **cerradas** mientras la partida sigue en curso; con la pregunta abierta no aparece ni su texto ni `correct_option_index`. Al terminar (`finished`/`cancelled`) se ve el detalle completo. La regla vale también para admin (el anfitrión puede ser jugador de su sala).
- **Partida en vivo solo para inscritos.** `GET /trivia/play/{gameId}` responde 403 a quien no esté inscrito (ni sea anfitrión o admin); los resultados (`/trivia/play/{gameId}/results`) también exigen haber participado. Regla central: `TriviaRoomAccess` (`canAccessRoom`, `canAccessGame`, `canViewResults`).
- **Tiempo real por canales privados.** Todos los eventos de Trivia viajan por `trivia.room.{roomId}`, `trivia.game.{gameId}` o `trivia.player.{userId}` como `PrivateChannel`; `routes/channels.php` autoriza con `TriviaRoomAccess`. Nunca usar `new Channel(...)` en eventos de Trivia (lo vigila un test). En la sala de espera el cliente se suscribe al estar inscrito: quien solo mira la sala sin unirse no recibe eventos en vivo hasta inscribirse.
- Cualquier dato nuevo que incluya la clave de una pregunta debe revelarse solo después de cerrarla (ver también `play()` y `TriviaAnswerResult`). Test: `test_game_detail_does_not_leak_the_correct_answer_while_the_question_is_open`.

## Comandos de mantenimiento (cron)

| Comando | Frecuencia | Función |
|---------|-----------|---------|
| `StartScheduledTriviaRoomsCommand` | 1 min | Inicia salas con `scheduled_at` vencido |
| `AutoFinishStaleTriviaGamesCommand` | 1 min | Cierra partidas inactivas |
| `CancelStaleTriviaRoomsCommand` | 5 min | Cancela y reembolsa salas abandonadas |
| `RetryFailedTriviaPrizePayoutsCommand` | 5 min | Reintenta pagos de premio fallidos |

---

## Rutas activas

Definidas en `routes/modules/games/trivia.php` (incluido desde `routes/web.php`).
No existe un sistema de API REST independiente — todo el flujo de jugador
usa Inertia; solo el envío de respuesta (`TriviaAnswerController`) es un
endpoint JSON puro consumido por el propio frontend Inertia.

---

## Tests

```bash
php artisan test tests/Unit/Domains/Trivia
php artisan test --filter=RoomServiceTest
```

Cobertura real (auditoría 2026-08-31): `RoomService` tiene una suite sólida
(22 tests). `GameEngineService`/`ScoreService`/`SubmitAnswerAction` tienen
cobertura parcial. **No hay tests** para `JoinRoomAction` (cobro real),
`PrizeDistributionService` (cálculo/reparto de premios), `StartGameAction`,
ni para ningún escenario de concurrencia — ver
`../history/TRIVIA_AUDIT_2026_08.md` en el archivo histórico enlazado para el detalle de
hallazgos y qué falta blindar antes de confiar en este flujo bajo carga.

---

## Historial de esta documentación

Este README reemplazó una versión anterior que describía un diseño nunca
construido (WebSocket nativo, endpoints `/api/trivia/*`, componentes
`Components/Trivia/Room/*` inexistentes). Ese sistema paralelo (`Api\Trivia\*`,
`routes/trivia.php`, `Game.vue`/`Results.vue`) fue código muerto — nada lo
renderizaba y llamaba rutas inexistentes — y se eliminó el 2026-08-31.

## Editar una sala con jugadores inscritos

`RoomService::updateRoomConfig` bloquea la fila de la sala mientras edita (una inscripción o inicio simultáneos esperan) y, si ya hay inscritos (no abandonados), **fija la economía**: cuota y moneda de entrada, cuotas por moneda, tipo y modelo de premio, moneda del premio, reparto, equipos y reglas (clásico/battle). Solo se aceptan cambios que no perjudican a quienes ya pagaron: **subir** el premio o el aporte del sponsor, **bajar** la comisión de la plataforma, ampliar el máximo de jugadores, cambiar título/descripción/horario/visibilidad. `max_players` tampoco puede quedar por debajo de los inscritos. El rechazo es un 409/422 con mensaje; para cualquier otro cambio hay que cerrar la sala (se reembolsa a todos) y crear otra. La pantalla de edición muestra un aviso con el número de inscritos (`enrolledPlayers`). Antes se podía subir la comisión o bajar el premio después de que los jugadores pagaran.
## Comodín 50/50: una vez por pregunta

El 50/50 se sortea **una sola vez** por jugador y pregunta y el resultado queda en Redis (`trivia:powerup:{partida}:{jugador}:{pregunta}:fifty_fifty`, 120 s). Repetir la petición (doble clic, reintento, o intentar ver otro sorteo) devuelve las mismas opciones ocultas con `repeated: true`, sin gastar otro uso gratis ni otro `TRIVIA_HINT_TICKET`. Antes cada llamada volvía a sortear y, cruzando dos resultados, se deducía la respuesta correcta. Si dos peticiones llegan a la vez, la segunda recibe 409 mientras la primera termina.

## Un gasto a la vez por jugador

`JoinRoomAction::execute` toma el candado de gasto del jugador (`responsible-gaming:spend:{usuario}`, el mismo de las compras de Bingo) antes de comprobar el límite de juego responsable y cobrar. Dos inscripciones del mismo jugador en salas distintas ya no pasan la comprobación a la vez; la segunda espera o, pasados 10 s, recibe 409 («Tienes otra compra o inscripción en proceso»).

## Cierre de sala sin carreras y privacidad del historial

- **Cerrar una sala (`destroy` / `forceClose`):** antes de reembolsar, `RoomService::claimForClosure` toma la sala bajo candado de fila y la pasa de `waiting` a `cancelling`. El inicio de partida (`canStart`) y la inscripción (exige `waiting`) ya la rechazan, así que ya no puede iniciar el anfitrión ni pagar un jugador entre la lectura del estado y el cierre (antes: sala cerrada con partida en marcha, o cobro sin reembolso). Si la partida ya está en curso responde 409. Si el reembolso falla la sala queda en `cancelling` y `trivia:cancel-stale-rooms` lo reintenta.
- **Ranking global (`/trivia/leaderboard`):** muestra solo el `username` (`TriviaPlayerName`), igual que la sala de espera y el marcador; antes mostraba nombre y apellido a cualquier usuario autenticado.
- **Historial (`/trivia/games`):** un jugador solo lista (y cuenta en las tarjetas) las partidas en las que participó, igual que el detalle (`/trivia/games/{id}`); antes veía título, código, ganador y puntaje de cualquier partida, incluidas las de salas privadas. Admin y superadmin ven todas.

## Edición de sala: cuota por moneda

`UpdateRoomRequest` valida que cada moneda de `fee_by_currency` exista y esté activa. PHP convierte las claves numéricas del arreglo en enteros (`"5"` → `5`) y el id de la moneda llega de la BD como texto; la comparación estricta entre ambos rechazaba **toda** moneda con id numérico («Una de las monedas de entrada seleccionadas no está disponible»), así que no se podía guardar una sala con cuota por moneda desde el formulario. Ahora se comparan como texto; una moneda inexistente o inactiva sigue rechazándose.

## Reparto de premios: puestos sin dueño y empates

`PrizeDistributionService::planPayouts` es la única fuente de verdad de «quién cobra qué» (la usan el cierre de la partida y `trivia:retry-failed-prize-payouts`, así que ambos calculan lo mismo):

- **Solo cobra quien acertó al menos una pregunta.**
- **Los puestos sin dueño suben a los demás.** Si hay menos jugadores que puestos pagos, o los de abajo no acertaron nada, esa parte ya no se queda en la casa: se reparte entre los puestos que sí tienen dueño, en proporción a sus porcentajes (60/25/15 con dos ganadores → 70,6 % / 29,4 %; con uno → 100 %). La casa solo se queda con su comisión declarada (`platform_rake_percent`). Si nadie acierta nada no se paga nada.
- **Los empates se dividen.** Mismos aciertos y mismo tiempo medio de respuesta (en ms): los empatados suman los montos de los puestos que ocupan y los reparten por igual (empate por el 1.º con 60/25/15 → 42,5 y 42,5; el 3.º cobra 15). Distinta racha máxima ya no desempata el pago (sí el orden del ranking).
- Antes: cada puesto vacío se saltaba y, en pozo, su parte se quedaba en la casa; los empates se pagaban por orden de llegada.

### Aviso de cobertura del premio garantizado

Al crear o editar una sala con premio **garantizado fijo** y cuota de entrada en la misma moneda del premio, el formulario muestra cuántos jugadores hacen falta para que las entradas cubran el premio (`useTriviaPrizeCoverage`) y avisa en rojo si ni con la sala llena se cubre. No bloquea: la decisión es del organizador. No aplica a salas gratis (el premio es una promoción), a pozo, a premio acumulado ni a monedas distintas. El aporte del sponsor no cuenta como riesgo de la plataforma.

## Cachés de lectura

- **Ranking y estadísticas globales** (`/trivia/leaderboard`, `/trivia/stats`) recorren todas las partidas y son iguales para todos: se comparten `TRIVIA_REPORTS_CACHE_SECONDS` (60 s; `0` las apaga). El ranking tiene una entrada por periodo; un periodo desconocido cuenta como «todo».
- **Lobby:** máximo 200 salas por consulta, un solo recorrido para los conteos y el catálogo de modos de juego en caché 5 min.
- **Banco de preguntas (admin):** los cinco conteos son una consulta; la búsqueda escapa `%`, `_` y `\` (antes `%` coincidía con todo) y se limita a 100 caracteres.


## Tiempo real y experiencia (sondeos y contadores)

- **Sala de espera:** la consulta de respaldo del estado de la sala va cada 30 s con el socket conectado (el evento de inicio llega solo) y cada 8 s si está caído o reconectando; al reconectar consulta de inmediato. Con 1000 jugadores esperando pasa de ~125 a ~33 peticiones por segundo.
- **Lobby:** se mantiene al día solo (`useTriviaLobbyRefresh`): cada 25 s con la pestaña visible, y al volver a ella, pide únicamente `rooms` y `stats`; no apila peticiones. Los filtros también piden solo esos datos.
- **«Respondieron N de M»:** la confirmación de `POST .../answer` devuelve `answered_count` y `players` (el contador de caché que ya decide el cierre anticipado), y la pantalla de espera los muestra. Son solo números, sin opciones ni resultado, y aproximados; sin broadcast por respuesta.
- **Ranking y estadísticas:** muestran «Actualizado hace X» (`generatedAt`, la hora en que se calculó la copia en caché de 60 s).
## Crons y retención

- **`trivia:prune`** (diario, en el panel de tareas; `--dry-run` para contar): borra las respuestas, usos de poderes y eventos de partidas terminadas o canceladas hace más de `TRIVIA_RETENTION_ANSWERS_DAYS` días (180; `0` = no borrar), por lotes de `TRIVIA_RETENTION_CHUNK` partidas. Conserva partidas, puntajes, participantes, preguntas de la partida y premios. Las métricas de administración que leen respuestas ven hasta esa antigüedad.
- **`trivia:retry-failed-prize-payouts`** solo revisa partidas terminadas en los últimos `TRIVIA_PRIZE_RETRY_DAYS` días (14) y carga sus salas de una vez; antes recorría toda la historia cada 5 minutos con varias consultas por partida. Un premio sin resolver pasada la ventana se atiende a mano desde el panel.
- **Reembolso de una sala cancelada:** un participante que no se puede reembolsar (sin wallet activa, sin movimiento original) ya no frena a los demás: se reembolsa a todos los posibles y al final se avisa con el error; la sala queda en `cancelling` y el siguiente intento completa solo lo que falta (cada reembolso es idempotente).
- **Inicio exacto de salas programadas:** al crear o cambiar la hora de una sala se encola `StartScheduledTriviaRoom` con retraso hasta `scheduled_at`; el cron por minuto sigue de respaldo (cola caída, jugadores que llegan después del mínimo). El job se descarta si la sala ya no espera o cambió de hora. La lógica es la misma (`ScheduledRoomStarter`).
- **`trivia:notify-starting-soon`** lee de una vez a quién ya avisó (una operación de caché por sala y minuto, no una por jugador).
- Índices nuevos: `trivia_games(status, ended_at)` y `trivia_scores(created_at)`.
## Cierre de partida robusto

- **Puntajes en lote:** al terminar, `TriviaFinalResultsWriter` guarda puntajes y participantes con un `UPDATE ... FROM (VALUES ...)` por tramo de 250 jugadores (antes ~3 consultas por jugador).
- **Lo lento va aparte:** ratings de habilidad, XP y logros los hace el job `FinalizeTriviaGame` (cola de Trivia, 300 s, 3 intentos), después de repartir premios y avisar a los clientes. Es idempotente: el rating se marca por partida y la participación se omite a quien ya la tiene. Si falla un jugador, el reintento retoma solo a quien falta.
- **Recuperación:** si el cierre confirmó la base y murió antes de avisar o de dar XP, el watchdog (`finishGameFromDatabase`) vuelve a avisar `trivia.game.finished` y a encolar el job.
- **Tiempo del job:** la fase `advance` de `AdvanceTriviaQuestion` tiene 120 s (la de cierre sigue en 10 s), porque puede terminar la partida.
- **Rachas:** se calculan recorriendo las respuestas en streaming (por jugador y hora), sin cargar todas en memoria.
- **Estado en Redis:** `updateField` toma un lock corto por partida (`trivia:game:{id}:state-write`) para que el cierre de pregunta y la pausa no se pisen; si no lo obtiene en 2 s escribe igual.

## Avisos del ciclo por cola propia

- Pregunta enviada/cerrada, inicio, pausa, reanudación, cancelación y final **ya no se publican en Reverb dentro del job o la petición que los origina** (esperaban hasta 5 s con el lock de avance tomado y, si fallaban, el aviso se perdía). Ahora son `ShouldBroadcast` en la cola `trivia-events` (`TRIVIA_BROADCAST_QUEUE`), con 3 intentos y espera de 1 s y 3 s.
- **Orden:** la atiende UN solo worker (`queue-trivia-events`, `--sleep=0.1`); una cola con un consumidor es FIFO, así que los avisos llegan en el orden en que se generaron. No subas sus réplicas. Si cae, el worker general la atiende en último lugar como respaldo.
- **Reloj del cliente:** `server_timestamp` se toma al publicar (no al crear el aviso) para que el retraso de la cola no desajuste la cuenta atrás. `next_question_at_ms` se sigue calculando desde que se cerró la pregunta.
- **Vuelta atrás sin redesplegar código:** `TRIVIA_BROADCAST_QUEUED=false` los vuelve síncronos como antes.
- **Qué NO cambia:** los avisos de lobby (`TriviaJoinBroadcaster`), los de batalla (`TriviaBattle*`), entrada comprada, jugador que sale, el ranking en vivo y los de otros juegos.
- El cliente ya se resincroniza con el estado HTTP si pierde un aviso, así que un reintento tardío no deja la partida colgada.

## Auditoría de consultas (rendimiento)

- **Estadísticas globales (`/trivia/stats`):** de ~22 consultas a 9; cada tabla se recorre una vez con agregados `FILTER` (con 200 000 participantes, las cinco cifras de participantes pasaron de 140 ms a 91 ms). Sigue cacheado `TRIVIA_REPORTS_CACHE_SECONDS` (60 s).
- **«Tengo un código»:** `upper(code) = ?` no podía usar el índice de `code` y recorría toda la tabla de salas en cada intento (100 000 salas: 15,8 ms → 0,4 ms). Migración `2027_01_06_000001_add_trivia_rooms_code_upper_index` con un índice sobre `upper(code)`. Tras desplegar: `php artisan migrate --database=pgsql_trivia --path=database/migrations/trivia`.
- Sin N+1 ni consultas repetidas relevantes en las rutas de partida (`answer`, `join`, `state`).

## Estructura del código (refactor)

Los controladores y el motor quedaron como adaptadores finos; la lógica vive en colaboradores de `app/Domains/Games/Trivia/Services/`:

- `TriviaAnswerSubmissionService` — recibir una respuesta (`TriviaAnswerController::store` solo valida el formato y traduce a HTTP): inscripción, pregunta activa, plazo con reloj del servidor, bot gate, puntos, transacción respuesta+score y cierre anticipado.
- `TriviaLobbyPresenter`, `TriviaWaitingRoomPresenter`, `TriviaPlayPagePresenter`, `TriviaResultsPagePresenter` — datos de las páginas del jugador (antes eran métodos de 110–220 líneas en `TriviaGameController`, ahora ~265 líneas en total).
- `TriviaGameFinisher` — cierre de partida con el lock ya tomado (ranking, premios, equipos, broadcasts). `GameEngineService::finishGame` conserva el lock y delega.
- `GameEngineService::startGame` y `sendNextQuestionLocked`, `RoomService::leaveRoom` y `CancelStaleTriviaRoomsCommand::handle` se dividieron en fases privadas (`createGameLocked`, `pickNextQuestion`, `buildQuestionDto`, `persistLeave`/`syncRedisAfterLeave`, `claimRoom`/`finalizeCancellation`).

Sin cambios de comportamiento, rutas, migraciones ni variables.

## Partida rápida PvP

El jugador elige **moneda, entrada y tamaño de mesa** (2, 3, 5, 10… jugadores) y el sistema lo empareja con rivales que buscaron lo mismo. Pozo = entrada × jugadores; se descuenta la comisión (`TRIVIA_PVP` → `config('trivia.pvp.rake_percent')`, 10 %, tope 30 %) y el neto se reparte según `config('trivia.pvp.payouts')` por tamaño (por defecto el ganador se lo lleva todo). Ejemplo: entrada 5 × 10 jugadores → pozo 50, comisión 5, ganador 45. Desactivado por defecto (`TRIVIA_PVP_ENABLED`): **requiere revisión legal por país antes de activarlo**.

- **Flujo:** `POST /trivia-game/pvp/queue` crea un ticket (`trivia_pvp_tickets`, un solo ticket abierto por jugador) y lanza `TriviaPvpMatchJob` (más reintentos a +10/20/30/45 s); la pantalla `/trivia-game/pvp` consulta `GET /trivia-game/pvp/status` cada 2,5 s y entra a la partida cuando hay mesa. `DELETE` cancela. El cron `trivia:pvp-sweep` (cada minuto) vence búsquedas (`search_timeout_seconds`), libera tickets atascados, arma mesas pendientes y borra tickets viejos (`retention_days`).
- **Dinero:** la entrada se cobra **al completar la mesa**, no al buscar: vencer o cancelar no mueve dinero. Si al cobrar alguien ya no puede pagar (saldo, límites de juego responsable, sin billetera), la mesa se deshace, se reembolsa lo cobrado, ese ticket queda `failed` con su motivo y los demás siguen buscando. Sin bots: si no hay rivales, se vence.
- **Emparejamiento (`TriviaPvpMatcher`):** por bucket (moneda, entrada, tamaño) con lock; el ticket más antiguo es el ancla y se le suman los de rating más cercano (`TriviaSkillRating`) dentro de una ventana que se amplía con la espera (`rating_window` + `rating_widen_per_10s`).
- **Anti-colusión:** nunca se sientan juntos dos tickets con la misma red (hash de IP) o el mismo dispositivo, ni dos jugadores que ya compartieron `max_repeat_pairing_24h` mesas en 24 h. Se aplican además las banderas anti-trampa normales de Trivia y los límites/autoexclusión de juego responsable.
- **Sala:** privada, creada por el sistema (`host_id` = `trivia.pvp.system_host_id`), `settings = {pvp: true, pvp_size: N}`. Para estas salas `TriviaRoomRules::minPlayers` exige el tamaño completo y `PrizeDistributionService` no fuerza los 3 puestos mínimos del pozo (el reparto lo fija la configuración y el jugador lo ve antes de pagar).
- **Reto a amigos por código:** `POST /trivia-game/pvp/challenge` crea un reto (misma moneda, entrada y tamaño, vence a los `challenge_timeout_seconds`, 300 s) y devuelve un código de 6 caracteres; los amigos lo escriben en `POST /trivia-game/pvp/challenge/join`. Los tickets con código solo se emparejan entre sí (nunca con la búsqueda abierta) y, entre amigos, no se aplican las reglas de red/dispositivo/repetición; el cobro, los límites de juego responsable y el reembolso funcionan igual. Si el creador cancela, el reto se cierra para todos; si se va un amigo, solo sale él. La sala lleva `settings.pvp_challenge`.
- **Avisos:** al completarse la mesa cada jugador recibe una notificación `TRIVIA_PVP_MATCHED` (campana/push) con el enlace a la partida, y si vuelve a la pantalla PvP ve «volver a la partida» durante 5 minutos. El rating (`TriviaSkillRating`) se actualiza al terminar como en cualquier partida (`FinalizeTriviaGame`).
- **Abandono:** salir durante la partida no abandona la inscripción (el motor conserva el snapshot): quien deja de responder suma 0 y el pozo, ya cobrado a todos, se reparte entre quienes puntúan más. No hay reembolso por abandonar una vez empezada la partida.
- **Pantalla de administración:** `/trivia-pvp-admin` (menú Trivia → Administración → «Configurar PvP», solo admin/superadmin; `TriviaPvpAdminController`, servicio `TriviaPvpSettings`). Edita encendido, comisión (0–30 %), tamaños de mesa (2–50), entradas por moneda activa, reparto por tamaño (suma 100 %, un puesto no cobra más que el anterior, como mucho tamaño−1 puestos), preguntas (3–20) y segundos por pregunta (5–60), con vista previa del premio de cada mesa. Lo guardado (`trivia_pvp_settings`) pisa a `config('trivia.pvp')`; «Volver a la configuración del servidor» lo borra. Un cambio solo afecta a las mesas que se arman después. Encender exige confirmar la revisión legal y tener preguntas suficientes en el banco. Cada cambio guarda quién lo hizo y el antes y después (`trivia_pvp_setting_changes`, últimos 10 en pantalla). Migración `trivia/2027_01_27_000001`; sin ella rige la configuración.
- **Robustez del emparejamiento (auditoría):** el barrido (`trivia:pvp-sweep`) libera tickets `matching` por lo que llevan reclamados (`claimed_at`, migración `trivia/2027_01_28_000001`), no por su antigüedad: antes un reto viejo podía liberarse en plena preparación de su mesa y cobrarse dos veces. `TriviaPvpTableService::recoverStuck` rescata mesas a medias (sala sin empezar → cancelación con reembolso y tickets `failed`; partida ya empezada → tickets `matched`). Los intentos de emparejar se comparten por bucket (`Cache::add`) en lugar de lanzar 5 jobs por jugador. Cambiar condiciones que afectan al dinero (encendido, comisión, mesas, entradas, reparto) vence las búsquedas abiertas: nadie paga con condiciones distintas a las que aceptó. Pausar, reanudar, iniciar sala y los límites/autoexclusión de juego responsable tienen límite de frecuencia (`trivia-control`, 30/min por usuario).
- **Métricas:** ver `TRIVIA_METRICAS.md` → «Partida rápida PvP».
- **Código:** `TriviaPvpOptions` (opciones y vista previa), `TriviaPvpQueue` (tickets), `TriviaPvpMatcher`, `TriviaPvpTableService` (sala, cobro, arranque, deshacer), `TriviaPvpMetricsService`, `TriviaPvpController`, `TriviaPvpMatchJob`, comando `trivia:pvp-sweep`; frontend `Pages/Games/Trivia/Pvp.vue` + `usePvpQueue.ts`.
