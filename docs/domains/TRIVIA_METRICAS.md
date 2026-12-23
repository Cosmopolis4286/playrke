# Trivia: métricas de preguntas, embudo, economía y disputas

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

## Cómo se calcula

- **Preguntas:** alertas solo con ≥ 30 respuestas en el rango: *muy fácil* (≥ 95 % de acierto), *muy difícil* (≤ 10 %) y *clave dudosa* (la opción más elegida no es la marcada como correcta y la eligió ≥ 50 %: posible clave mal cargada). También agrega acierto y tiempo por categoría y dificultad declarada, y cuenta las preguntas activas sin uso. `times_used` se recalculó en la migración desde `trivia_answers`.
- **Curva de abandono:** `answered_count / players_count` por número de pregunta; cuenta respuestas recibidas (incluye tardías u omitidas), así que mide quién dejó de participar. Solo existe para partidas posteriores a esta función.
- **Embudo:** «respondieron» = hay al menos una fila en `trivia_answers` del jugador en la partida de la sala; «terminaron» = tiene fila en `trivia_scores`. Las salidas del lobby usan `left_at` (migración: se aproximó con `updated_at` en las ya abandonadas).
- **Economía:** solo salas cerradas del rango (hasta 200). Margen = entradas (USD) + patrocinio − premios pagados (`prize_status = claimed`); los revertidos por disputa no cuentan. Los premios y el patrocinio se convierten con la tasa activa actual de la moneda del premio.
- **Disputas:** el motivo se elige en el formulario de disputa de la sala (`reason_code`): clave incorrecta, sospecha de trampa, cuentas múltiples, error técnico, problema de pago u otro. Si la reversión queda pendiente (wallet inactiva) la disputa se registra igual. «Tiempo» = horas entre el cierre de la sala y la disputa.

El registro de preguntas enviadas/cerradas es *best-effort*: un fallo se deja en el log y nunca interrumpe la partida.
