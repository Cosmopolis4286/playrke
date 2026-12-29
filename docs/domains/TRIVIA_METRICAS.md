# Trivia: métricas de preguntas, embudo, economía, disputas, comodines, retención, anti-trampa y dificultad

Regla del proyecto: todo dato guardado para métricas tiene su endpoint y su vista.
Las rutas exigen `games.trivia.rooms.manage` (admin/superadmin): muestran dinero de la plataforma, por eso **no** usan `games.trivia.stats.view`, que también tienen los jugadores.
Vista: Trivia → **Métricas** (`/trivia/metrics`), con rango de fechas (últimos 30 días por defecto). Cada bloque se carga por separado.

| Dato | Se guarda en | Endpoint | Bloque de la vista |
|---|---|---|---|
| Acierto, tiempo, opción más elegida y respuestas por pregunta | `trivia_answers` (ya existía); `trivia_questions.times_used` ahora se incrementa al enviar la pregunta | `GET /trivia/metrics/questions` | Calidad del banco de preguntas |
| Jugadores / respondieron / acertaron en cada pregunta de cada partida | `trivia_game_questions` (`players_count`, `answered_count`, `correct_count`, `sent_at`, `question_duration_ms`), antes nunca se llenaba | `GET /trivia/metrics/funnel` (curva) | Embudo de salas → curva de abandono |
| Inscritos → confirmados → respondieron → terminaron → ganaron; salidas del lobby | `trivia_participants` (`confirmed_at`, `status`, `prize_won`, nuevo `left_at`) + `trivia_answers` / `trivia_scores` | `GET /trivia/metrics/funnel` | Embudo de salas |
| Entradas, patrocinio, premios pagados y margen por sala y categoría; ocupación | `trivia_participants.paid_amount_usd`, `prize_won`, `prize_status`; `trivia_rooms` | `GET /trivia/metrics/economy` | Economía por sala |
| Disputas de premios: código de motivo, texto, quién y cuándo | `trivia_participants` (`disputed_at`, `disputed_by_user_id`, `dispute_reason_code`, `dispute_reason`) | `GET /trivia/metrics/disputes` | Disputas de premios |
| Cada uso de comodín: tipo, pregunta, origen (gratis / ticket) | `trivia_powerup_uses` (nueva) + `trivia_answers` + `trivia_participants` | `GET /trivia/metrics/powerups` | Comodines (power-ups) |
| Jugadores nuevos de Trivia, pago de la primera sala, regreso en 7 y 30 días | `trivia_participants` (primera y segunda inscripción) + `users.created_at` | `GET /trivia/metrics/retention` | Jugadores nuevos y retención |
| Señales anti-trampa de Trivia, suspensiones y falsos positivos; jugadores rápidos y casi perfectos | `anti_cheat_flags` (`game_slug = trivia`), `user_suspensions.outcome`, `trivia_answers` | `GET /trivia/metrics/anticheat` | Anti-trampa en Trivia |
| Dificultad declarada vs. real por categoría | `trivia_questions.difficulty/category` + `trivia_answers` | `GET /trivia/metrics/difficulty` | Dificultad declarada vs. real |
| Dispositivo, tipo de conexión y retraso de cada respuesta | `trivia_answers.device/network_type/client_response_ms/net_delay_ms` (nuevas) | `GET /trivia/metrics/latency` | Latencia por dispositivo y conexión |
| Inscripciones y partidas por hora y día de la semana, ocupación media por hora | `trivia_participants.created_at`, `trivia_games.started_at/player_count`, `trivia_rooms` | `GET /trivia/metrics/peak-hours` | Horarios pico |
| Inscripciones frenadas por límite de gasto o autoexclusión, jugadores con límites y autoexcluidos | `trivia_blocked_joins`, `player_gaming_limits` | `GET /trivia/metrics/responsible-gaming` | Juego responsable |
| Gasto del jugador por periodo y juego (Bingo + Trivia), límites y autoexclusión | `trivia_participants.paid_amount_usd`, `bingo_card_lots`, `player_gaming_limits` | `GET /trivia/responsible-gaming/data` (jugador) | Menú Trivia → **Juego responsable** (jugador) |

## Cómo se calcula

- **Preguntas:** alertas solo con ≥ 30 respuestas en el rango: *muy fácil* (≥ 95 % de acierto), *muy difícil* (≤ 10 %) y *clave dudosa* (la opción más elegida no es la marcada como correcta y la eligió ≥ 50 %: posible clave mal cargada). También agrega acierto y tiempo por categoría y dificultad declarada, y cuenta las preguntas activas sin uso. `times_used` se recalculó en la migración desde `trivia_answers`.
- **Curva de abandono:** `answered_count / players_count` por número de pregunta; cuenta respuestas recibidas (incluye tardías u omitidas), así que mide quién dejó de participar. Solo existe para partidas posteriores a esta función.
- **Embudo:** «respondieron» = hay al menos una fila en `trivia_answers` del jugador en la partida de la sala; «terminaron» = tiene fila en `trivia_scores`. Las salidas del lobby usan `left_at` (migración: se aproximó con `updated_at` en las ya abandonadas).
- **Economía:** solo salas cerradas del rango (hasta 200). Margen = entradas (USD) + patrocinio − premios pagados (`prize_status = claimed`); los revertidos por disputa no cuentan. Los premios y el patrocinio se convierten con la tasa activa actual de la moneda del premio.
- **Disputas:** el motivo se elige en el formulario de disputa de la sala (`reason_code`): clave incorrecta, sospecha de trampa, cuentas múltiples, error técnico, problema de pago u otro. Si la reversión queda pendiente (wallet inactiva) la disputa se registra igual. «Tiempo» = horas entre el cierre de la sala y la disputa.

El registro de preguntas enviadas/cerradas es *best-effort*: un fallo se deja en el log y nunca interrumpe la partida.

## Comodines, retención, anti-trampa y dificultad

- **Comodines:** `TriviaPowerUpService::recordUse()` guarda cada uso (best-effort) con el origen: `free` (uso gratis de la partida) o `ticket` (consumió un `TRIVIA_HINT_TICKET` del marketplace). «Acierto al usarlo» es el % de respuestas correctas en la pregunta donde se usó, contra el acierto general del rango (la diferencia son los puntos de «ventaja»); *saltar* no tiene respuesta que medir. Se compara el % de premiados entre quienes los usaron y quienes no, solo en salas donde hubo algún uso. El uso se registra desde esta función; los comodines anteriores solo quedan en el contador JSON. Las habilidades de Trivia Battle ya tienen su propio reporte de balance (`TriviaBattleBalanceReport`).
- **Retención:** jugador nuevo = primera inscripción (sin contar las abandonadas en el lobby). «Volvió» = segunda inscripción dentro de 7 / 30 días; solo se evalúa a quienes ya cumplieron ese plazo. También muestra cuánto tardan en jugar su primera sala tras registrarse (mismo día / primera semana / después).
- **Anti-trampa:** señales por tipo y por cada 1000 respuestas, salas con más señales, suspensiones originadas por señales de Trivia y su tasa de falsos positivos (el resultado se elige al resolverlas). La lista de «rápidos y casi perfectos» (≥ 20 respuestas, media bajo `anticheat.trivia.suspicious_avg_ms` = 1200 ms, ≥ 90 % de acierto) es solo una pista para revisar; muestra `username`.
- **Dificultad:** real = fácil si el acierto es ≥ 75 %, difícil si < 40 %, media en medio. Se listan las preguntas con ≥ 30 respuestas cuya dificultad real no coincide con la declarada, para recalibrar `difficulty`.

## Latencia y horarios pico

- **Latencia:** cada respuesta guarda `device` (mobile / tablet / desktop / other, según el user-agent), `network_type` (`navigator.connection.effectiveType`: slow-2g, 2g, 3g, 4g; solo Chrome y Android lo exponen, el resto queda «desconocido»), el tiempo que reportó el cliente y `net_delay_ms` = tiempo del servidor − tiempo del cliente (mínimo 0). Es una cota del retraso con que llega la respuesta, no un ping exacto. El bloque compara por dispositivo y conexión el retraso medio y p95, el % de respuestas tardías y el acierto, y muestra cómo crecen las tardías con el retraso. Solo cuenta respuestas posteriores a esta función. Sirve para decidir si hay que dar más margen de tiempo a conexiones lentas.
- **Horarios pico:** mapa de calor de inscripciones (día × hora) en la zona horaria de la aplicación, hora pico, partidas y jugadores por día y hora, y ocupación media de las salas cerradas por hora de inicio. Sirve para programar las salas cuando hay más gente.

## Juego responsable

- Los **límites de gasto** (diario/semanal/mensual, USD) y la **autoexclusión** son los mismos de Bingo (`player_gaming_limits`, `ResponsibleGamingService`): un solo tope por jugador para ambos juegos. Bajar un límite rige ya; subirlo o quitarlo espera 24 h; la autoexclusión solo se amplía.
- **Control:** `JoinRoomAction` valida antes de cobrar (`gasto del periodo + esta entrada ≤ límite`). Si no cabe responde 422 («supera tu límite de gasto…») y, si está autoexcluido, 403; no se cobra ni se inscribe. Las salas gratuitas no se frenan.
- **Gasto de Trivia:** suma `trivia_participants.paid_amount_usd` (lo pagado convertido a USD con la tasa del momento; antes la columna no se llenaba, así que las inscripciones anteriores cuentan 0) de inscripciones vigentes: no abandonadas, no reembolsadas ni de salas canceladas. Salir del lobby devuelve la entrada y libera el gasto. No incluye el bono por separado: cuenta lo pagado.
- **Métrica:** cada inscripción frenada queda en `trivia_blocked_joins` (motivo, periodo, importe en USD). El reporte muestra solo conteos (jugadores con límites, autoexcluidos ahora, frenadas, % sobre los intentos de pago, por motivo y periodo, importe no gastado); nunca los montos de límite de un jugador concreto.
- **Jugador:** `/trivia/responsible-gaming` (mismas pantalla y acciones que `/bingo/responsible-gaming`, con el desglose de gasto Bingo/Trivia) y un aviso en la sala de espera de las salas de pago.

## Partida rápida PvP

- **Endpoint:** `GET /trivia/metrics/pvp?from=&to=` (permiso `games.trivia.stats.view`), bloque «Partida rápida PvP» en `/trivia/metrics`. Servicio `TriviaPvpMetricsService`.
- **Búsquedas:** buscando ahora, tickets por estado (emparejados, vencidos, cancelados, fallidos), % de búsquedas que terminan en partida (`matched / (matched + vencidos + cancelados + fallidos)`), espera media y p90 hasta emparejarse, y motivos de fallo (saldo, límite, sin billetera, no pudo empezar).
- **Retos entre amigos:** `tickets.challenge_matched` cuenta los jugadores que jugaron en un reto por código (ya incluidos en los emparejados).
- **Mesas y dinero:** mesas y jugadores por tamaño; por moneda, lo cobrado, lo pagado en premios y la diferencia (la comisión de la casa), solo de salas PvP cerradas en el rango.
- **Abuso:** banderas anti-trampa de partidas PvP agrupadas por señal (conteo de banderas y de jugadores). Solo agregados: nunca identidades.
