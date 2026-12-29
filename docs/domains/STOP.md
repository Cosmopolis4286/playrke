# Stop (Basta / Tutti Frutti) — diseño

> Estado: **dominio base implementado** (motor de rondas, puntuación y validación por diccionario, sin HTTP, tiempo real, interfaz ni dinero). El resto del documento sigue siendo propuesta. El código versionado prevalece sobre este documento.

### Qué existe hoy (`app/Domains/Games/Stop`)

- **Datos** (MySQL, `database/migrations/stop/`): categorías, diccionario, salas, partidas, jugadores, rondas y respuestas.
- **Servicios:** `StopGameService` (crear, unirse, empezar, avanzar, terminar y ranking), `StopRoundService` (iniciar ronda, guardar respuesta, ¡STOP!, cerrar), `StopRoundScorer` (puntuación pura), `StopAnswerValidator` (letra + diccionario), `StopWordNormalizer`, `StopLetterPicker`.
- **Reglas del servidor:** el reloj es del servidor (cuenta regresiva → respuestas → plazo/gracia); cada mutación de la ronda bloquea su fila, así que solo hay un ¡STOP! ganador y cerrar es idempotente. En esta fase el orden estricto lo da el bloqueo de base de datos, no Redis.
- **Palabras desconocidas:** `config('stop.unknown_word_policy')`: `pending` (queda `pending_review`, puntúa 0) o `accept`. La votación de jugadores y el aprendizaje del diccionario **no** están implementados.
- **"Única" vs "sola":** "sola" (150) = nadie más tiene una respuesta *válida* en esa categoría; una respuesta inválida de otro jugador no quita el punto extra.
- **Consenso en palabras desconocidas:** con `pending`, una palabra que el diccionario no conoce y que escriben **al menos 2 jugadores distintos** en la misma categoría (`STOP_UNKNOWN_WORD_CONSENSUS_MIN`, 2; 0 o 1 lo apaga) vale en esa ronda (`status = valid`, `reason = unknown_word_consensus`, puntúa como compartida) y sigue entrando a la cola de votación. Debe tener forma de palabra (solo letras, hasta 3 palabras); una sola persona la deja en `pending_review` con 0 puntos. El diccionario base es corto (~600 palabras por idioma; ~1.600 más con la carga masiva), por eso existe.
- **¡STOP! y palabras pendientes:** quien pulsa ¡STOP! recibe la penalización si alguna respuesta es inválida o falta; si solo le quedan palabras pendientes de revisión (pueden ser reales) no hay penalización ni bonus.
- **Revancha:** al terminar una partida, su anfitrión pulsa «Pedir revancha» (`POST /stop/games/{id}/rematch`, mismo rol que crear sala: admin/superadmin) y se crea una sala nueva en espera con los mismos ajustes (título, idioma, visibilidad, jugadores, rondas, categorías, tiempos) y **código nuevo**; el anfitrión entra solo. Solo una por partida (repetir devuelve la misma mientras espere; si ya empezó o se canceló, `STOP_REMATCH_NOT_AVAILABLE`, 409) y respeta el límite de salas abiertas del anfitrión. El aviso `stop.rematch.ready` (solo el id de la sala nueva, nunca el código) y el campo `game.rematch_game_id` del estado (solo mientras la sala nueva espera) hacen aparecer «Unirse a la revancha» a quienes jugaron: `POST /stop/games/{id}/rematch/join` los mete aunque la sala sea privada, siempre que hayan jugado esa partida y no la hayan abandonado (idempotente; cualquiera ajeno recibe 409). Migración: `stop_games.rematch_game_id`. El informe de balance y las métricas cuentan `rematches`.
- **Rendimiento:** el estado de la revisión pasó de 29 a 12 consultas (una sola lectura de jugadores, nombres —solo `username` y `first_name`—, idioma y respuestas) y el de ronda abierta de 9 a 7; `StopPerformanceBudgetTest` fija el presupuesto con 20 jugadores × 6 categorías. El cierre de ronda suma los puntos en un solo `UPDATE` (antes uno por jugador con la ronda bloqueada, incluso con +0). Guardar una respuesta ya no escribe una fila en `audits`: los modelos de alto volumen (`StopAnswer`, `StopAnswerReport`, `StopRound`, `StopPlayer`, `StopWordVote`) se excluyen con `protected bool $auditEnabled = false;` (opt-out del trait `Auditable`); sigue auditándose lo demás (salas, partidas, diccionario). El watchdog encuentra las partidas atascadas con una consulta, y hay índices para sus barridos (`stop_rounds(status, ends_at)`, `(status, grace_ends_at)`, `stop_games(status, created_at)`, `stop_rooms(status, updated_at)`). Reverb tiene tope de espera (`REVERB_BROADCAST_TIMEOUT`, 5 s, y `REVERB_BROADCAST_CONNECT_TIMEOUT`, 2 s; antes sin tope, ~30 s si se colgaba) para toda la aplicación.
- **Avisos del lobby juntados:** las entradas seguidas a una misma sala ya no son un mensaje cada una a todos los que miran el lobby: el primer aviso de la ventana (`STOP_LOBBY_COALESCE_SECONDS`, 1 s; 0 lo desactiva) sale al instante y el resto se resume en un único aviso final (`PublishStopLobbyRoom`, con el recuento real). Si la sala empezó o se canceló antes, el aviso final no hace nada (el de cierre ya salió). El worker de producción de las colas `stop,default` sondea cada 1 s (antes 3 s): el cierre y el avance de rondas se programan con `delay` y esa espera se sumaba a cada ronda.
- **Quien no participa recibe 404:** `STOP_NOT_IN_GAME` ahora responde 404 (no 403) y los endpoints de anfitrión (empezar, cancelar, revancha, invitar) responden 404 a un extraño y 403 a un jugador que no es el anfitrión, así que el código de estado no confirma que un id de sala (privada) existe.
- **Revisión de ronda:** dura `STOP_REVEAL_SECONDS` (8) con 4 jugadores o menos y suma `STOP_REVEAL_SECONDS_PER_PLAYER` (0,5 s) por cada uno de más hasta `STOP_REVEAL_SECONDS_MAX` (20); los barridos (watchdog, salud) esperan al máximo. La revisión trae `next_round_at_ms` e `is_last_round` y el cliente muestra «Siguiente ronda en N s» / «Resultado final en N s».
- **Interfaz de la ronda:** al empezar a escribir se enfoca la primera casilla vacía; Enter pasa a la siguiente y, en la última, pulsa ¡STOP! si está habilitado (`enterkeyhint` en móvil); aviso «Sin conexión en tiempo real» mientras el socket está caído (y estado al volver); en la revisión, mi respuesta primero y resaltada, luego por puntos; el lector de pantalla anuncia el tiempo solo en 30/20/10/5/3/2/1 s, la letra es una imagen con su etiqueta y la barra respeta `prefers-reduced-motion`.
- **Resiliencia del cliente en partida:** la última palabra escrita al vencer el reloj llega al servidor: el cliente envía al instante cuando queda ≤1 s y al perder el foco de la casilla, y el servidor tolera `STOP_ANSWER_LATENCY_GRACE_MS` (800, máximo 900) tras el vencimiento solo para guardar respuestas (el cierre se programa 1 s después). Un guardado que falla por la red o el servidor sigue pendiente y se reintenta (4 veces, cada 1,5 s) y un resync no lo pisa; un 409 (fuera de plazo) no se reintenta. Un fallo de red ya no deja ¡STOP! bloqueado ni apaga el resync de 15 s, y al volver a la pestaña se pide el estado al instante. Entre el 0 del reloj y la revisión se muestra «Calculando resultados…».
- **Reportar respuestas:** en la revisión de una ronda cerrada, cada jugador puede reportar la respuesta de *otro* (`POST /stop/answers/{id}/report`, motivo `offensive`, `spam` u `other`). Solo quien juega esa partida, una vez por respuesta (repetir es idempotente) y con un tope por jugador y partida (`STOP_REPORTS_MAX_PER_GAME`, 10); la propia respuesta o una ronda abierta dan `STOP_CANNOT_REPORT` (422) y pasarse del tope `STOP_TOO_MANY_REPORTS` (429). Cuando `STOP_REPORTS_HIDE_THRESHOLD` (3) jugadores distintos la reportan como `offensive` o `spam`, deja de mostrarse a los demás (`•••`; su autor sigue viéndola). `other` solo queda registrado. El estado trae `my_reports` (respuestas de la revisión ya reportadas) y cada respuesta de la revisión lleva su `id`. Tabla `stop_answer_reports` (se borra con la sala en `stop:prune`). El informe de balance y la pantalla de métricas cuentan reportes por motivo, respuestas ocultadas y las palabras más reportadas, nunca quién reportó ni a quién.
- **Métricas web (admin):** `GET /stop/admin/metrics` (página) y `GET /stop/admin/metrics/data?days=7|30|90|0` (JSON; 0 = todo el historial). Solo `admin`/`superadmin` (mismo grupo que la cola de palabras; 30 consultas/min). Muestra las mismas consultas que `stop:report` y `stop:health`: alertas, estado en vivo (partidas y salas, atascos, retraso p95 al cerrar rondas, cola de jobs, palabras pendientes), partidas terminadas/canceladas/abandonos, rondas (uso y penalización de ¡STOP!), calidad de las respuestas (estado, motivo, desconocidas, inválidas), tablas por letra y por categoría, palabras desconocidas más escritas, invitaciones y tamaño del diccionario. Solo recuentos, tasas y palabras: nunca identidades de jugadores. El informe se guarda 60 s (recorre las respuestas de la ventana); la salud se calcula siempre al momento. Hay enlaces desde la entrada de Stop (admins) y desde la cola de palabras. Las alertas de balance solo aparecen con 20 partidas terminadas o más.
- **Salir de una sala o partida:** `POST /stop/games/{id}/leave`. En la sala de espera, un jugador deja de serlo; si quien sale es el **anfitrión**, la sala pasa al jugador que lleva más tiempo dentro (recibe el código y el botón de empezar; el aviso `players.changed` lleva `host_changed` y los clientes piden su estado) y, si no queda nadie, se cierra y sale del lobby. En una **partida en curso** se marca `stop_players.left_at`: conserva sus puntos y su lugar en la clasificación (`left: true`), pero responder o pulsar ¡STOP! da `STOP_PLAYER_LEFT` (403). Es idempotente; una partida terminada o cancelada no se puede abandonar (409). La partida sigue para los demás (si nadie responde, la regla de inactividad la cancela). El informe de balance cuenta `players_left` (solo el recuento).
- **Aviso de rechazo:** cuando un invitado rechaza, el anfitrión recibe una notificación `STOP_INVITATION_DECLINED` con solo el nombre de usuario del invitado y el título de la sala (una sola vez; si el aviso falla, el rechazo queda guardado igualmente).
- **Moderar salas (expulsar y cerrar):** el **anfitrión** expulsa a un jugador mientras la sala espera (`POST /stop/games/{id}/players/{userId}/kick`, botón ✕ junto al nombre; no puede expulsarse a sí mismo). Un **admin** (`/stop/admin/rooms`, enlace «Salas» en la entrada de Stop) ve las salas abiertas (en espera o en juego, sin las de práctica) con anfitrión y jugadores por usuario (nunca el nombre real ni el código de la sala) y puede **cerrar** una sala (`POST /stop/admin/rooms/{id}/close`: queda cancelada para todos y el cierre de ronda ya programado no puntúa) o **expulsar** a un jugador en cualquier momento (`POST /stop/admin/rooms/{id}/players/{userId}/remove`; en juego conserva sus puntos y pasa a ausente). Un expulsado queda en `stop_game_bans` y **no vuelve a entrar a esa sala** (ni por código, ni por el lobby, ni aceptando una invitación; `STOP_REMOVED_FROM_ROOM`, 403); en otra sala juega normal. El expulsado recibe el aviso en vivo `stop.player.removed` y ve «Te expulsaron de esta sala». Cada acción queda en el registro (`[Stop] jugador expulsado…` / `sala cerrada por un admin`, con quién la hizo; la expulsión también guarda `by_user_id`). **Límites:** cerrar una sala no se guarda en base (solo en el registro); no hay forma de deshacer una expulsión; no hay expulsión «definitiva» de la cuenta ni aviso al admin cuando alguien reporta una sala. Migración: `stop_game_bans`.
- **Salas creadas por jugadores:** admin/superadmin crean como siempre (públicas o privadas, hasta 50 jugadores). Un **jugador** (cualquier usuario con sesión) también puede crear salas, con estas reglas (`StopHostingRules`, config `stop.player_rooms`): solo **privadas** (aunque pida pública; no salen en el lobby, se entra por código o invitación), hasta 12 jugadores, **correo verificado**, cuenta con ≥24 h, **1 sala en espera a la vez**, 10 salas por día, título en texto plano (sin etiquetas, sin `stop.blocked_words`), **30 invitaciones nuevas por día** y **no puede reinvitar a quien ya lo rechazó** (en cualquier sala suya). La revancha (`POST /stop/games/{id}/rematch`) ya no exige rol: la pide el anfitrión de la partida y aplica los mismos límites, y una sala pública heredada por un jugador (cuando el anfitrión se va y el cargo pasa a otro) se copia como privada. Códigos de error nuevos: `STOP_ROOM_CREATION_NOT_ALLOWED`, `STOP_HOST_EMAIL_UNVERIFIED`, `STOP_HOST_ACCOUNT_TOO_NEW`, `STOP_TOO_MANY_ROOMS_TODAY`, `STOP_TOO_MANY_INVITATIONS_TODAY` y `STOP_TITLE_NOT_ALLOWED` (es/en en `lang/*/errors.php`). La página de entrada recibe `canCreate` (ve el formulario), `isStaff` (ve los enlaces de administración y el selector de visibilidad) y `playerRoomMaxPlayers`. `STOP_PLAYER_ROOMS=false` devuelve el comportamiento anterior (solo personal). Stop sigue sin cuotas ni premios: crear sala no mueve dinero. **Lo que no hay:** una herramienta para que un admin cierre la sala de un jugador (las salas privadas en espera se cancelan solas a los 60 min con `stop:sweep`) ni expulsar jugadores de una sala.
- **Plurales y paquete de Venezuela:** un plural cuyo singular está **aprobado** en esa categoría vale como esa palabra y **puntúa como la misma** («gato» y «gatos» son una palabra compartida, no dos únicas). Reglas en `StopWordNormalizer::singularForms` (solo palabras sueltas de 4 letras o más; `-s`, `-es`, `-ces`→`z`, y en inglés `-ies`→`y`). Manda lo que el diccionario ya decidió (un plural rechazado sigue rechazado; un singular solo pendiente no cuenta) y no se aplica a `country`, `city`, `name`, `surname` ni `brand` (`stop.plural_folding.skip_categories`); se apaga con `STOP_PLURAL_FOLDING=false`. Solo se consulta lo que no está en el diccionario tal cual, así que la ruta normal no paga nada. **No** acepta erratas ni sinónimos: eso sigue siendo palabra desconocida (0 puntos salvo consenso o voto). Además, `database/seeders/data/stop_dictionary_es_ve.php` añade regionalismos y palabras comunes (lechosa, cambur, patilla, rosado, chinchorro, Barquisimeto, nombres, profesiones…); lo carga `StopDictionarySeeder` tras el base (idempotente, no pisa lo que la moderación decidió): tras desplegar, correr de nuevo `php artisan db:seed --class=StopDictionarySeeder`. **Pendiente: revisión de un hablante nativo.** Medición (181 palabras comunes escritas por mí, antes del paquete): 94 % cubiertas; las que faltaban eran regionalismos y nombres, que el paquete ya incluye. Esa cifra **no** mide la cobertura real (la muestra es mía y sesgada hacia lo común): la señal fiable será «palabras desconocidas más escritas» de `stop:report` con partidas reales.
- **Categorías solo en español:** además de las 8 originales, `database/seeders/data/stop_dictionary_es_categories.php` crea 9: **apellido, comida, deporte, marca, verbo, parte del cuerpo, prenda de ropa, bebida e instrumento musical** (~1 000 palabras en total, sin tildes ni mayúsculas al guardarse; se cargan con `php artisan db:seed --class=StopDictionarySeeder`, idempotente, y no reactivan una categoría que un moderador desactivó). No tienen palabras en inglés: `StopRoundService` prefiere para cada sala las categorías con palabras aprobadas **en su idioma**, así una sala en inglés nunca recibe «Apellido» (si no alcanzan las categorías, usa todas las activas como antes). **Límites:** (1) pendiente de **revisión de un hablante nativo** (ortografía, regionalismos que falten o sobren; las marcas incluyen nombres con espacios o signos que el normalizador compara sin ellos); (2) aún no hay en la pantalla de crear sala un selector de categorías: se sortean entre todas las activas, así que cada ronda mezcla las originales con las nuevas; (3) el plural se aplica a las nuevas salvo `surname` y `brand`, que se agregaron a `stop.plural_folding.skip_categories` (un apellido o una marca no tienen plural que valga como la misma palabra); (4) las categorías con muchas palabras de un solo uso (verbos) son más fáciles de repetir entre jugadores: se observará con `stop:report`.
- **Elegir categorías al crear la sala:** el formulario tiene un desplegable «Categorías (N de M)» con todas marcadas; el anfitrión puede desmarcar las que no quiera (mínimo las que se juegan por ronda, 6 por defecto). Solo se ofrecen las categorías activas, de dificultad normal y **con palabras aprobadas en el idioma de la sala** (`StopCategoryCatalog`; una sala en inglés no ve «Apellido»). El cliente manda `category_slugs` solo si desmarcó alguna; el servidor lo valida (`STOP_INVALID_CATEGORY_SELECTION`, 422: slug desconocido, no disponible en ese idioma o menos de las que se juegan por ronda) y guarda los ids en `stop_rooms.category_ids` (null = se sortean entre todas, como antes). `StopRoundService` juega solo con las elegidas que sigan activas; si ya no alcanzan, vuelve al sorteo general. La **revancha conserva la elección**. **Límites:** el modo práctica no tiene selector (usa todas); no se puede cambiar la elección con la sala ya creada; las categorías elegidas no se muestran todavía en el lobby. Migración: `category_ids` en `stop_rooms`.
- **Prueba de carga:** `php artisan stop:loadtest` (solo `APP_ENV=testing`; ver `scripts/loadtest/README.md`). Con 100 salas × 12 jugadores a la vez (7 200 respuestas, 1 200 jugadores): sin errores ni pérdidas, 5 consultas por respuesta, cierre y puntuación de 100 rondas **en paralelo** sin interbloqueos (p50 164 ms, máx 296 ms) y estado p95 ~100 ms. Es en una máquina de 4 núcleos compartida, sin Nginx/PHP-FPM, Reverb ni cola real: **no** demuestra cuántos jugadores aguanta producción; sirve para detectar regresiones y cuellos de botella de la aplicación.
- **XP, misiones y logros:** al terminar una partida, `StopRewardsService` (junto a las estadísticas, tras confirmar la transacción) reporta a cada jugador a `GameCompletionService`, el mismo punto que Bingo y Trivia: registra la participación (`game_participations`, `game = 'stop'`, `room_id` = id de la partida), da XP (`game_played` 25 / `game_won` 100, las mismas cantidades), cuenta para las **misiones diarias** de partidas jugadas/ganadas y evalúa **logros** (los genéricos: partidas jugadas/ganadas, primera partida, madrugador/nocturno…). Reglas contra el abuso (`stop.rewards`): la **práctica no da nada**; hacen falta **2+ humanos que llegaron al final** (quien abandonó no recibe); el jugador debe haber **escrito algo en la mitad de las rondas** jugadas (mínimo 2); ganar = posición 1 en una partida con 2+ finalistas (empatados ganan los dos); **tope de 5 partidas con recompensa por jugador y día**; idempotente por partida; nunca lanza. Además rige el tope diario de XP por fuente que ya tiene `UserLevelService`. `STOP_REWARDS=false` lo apaga. Variables: `STOP_REWARDS_MIN_PLAYERS`, `STOP_REWARDS_MIN_ROUNDS`, `STOP_REWARDS_MAX_PER_DAY`. **Logros propios de Stop** (`StopAchievementSeeder`, idempotente por código; tipo `custom`, evaluados en `AchievementService::checkCustomRequirement` con los datos que informa `StopRewardsService`): *Campeón de Stop* (1 victoria, 100 XP), *Rey del Stop* (5, 300 XP), *Leyenda del Stop* (25, 800 XP), *Dedo rápido* (10 veces ¡STOP!, 150 XP) y *Partida perfecta* (todas las respuestas escritas y válidas en una partida de 3+ rondas, 250 XP). Las victorias y los STOPs salen de `stop_player_stats` (que se guarda justo antes). La **pantalla final** muestra «+N XP» y los logros desbloqueados (`my_rewards` en el estado de la partida terminada; sin recompensa no sale nada). **Pendiente en producción:** `php artisan db:seed --class=StopAchievementSeeder` (no es una migración; sin correrlo no hay logros de Stop). **Límites:** (1) no hay misiones diarias propias de Stop (solo cuentan para las genéricas de partidas jugadas/ganadas); (2) el XP mostrado es el de la partida, sin los puntos de los logros; (3) los números de XP de los logros son una propuesta mía; (4) una sala privada entre cuentas del mismo dueño sigue pudiendo cobrar hasta el tope diario (la señal anti-trampa de `stop:signals` es solo para revisión humana); (5) las partidas jugadas antes de este cambio no se reconocen.
- **Carga masiva del diccionario:** `php artisan stop:import-dictionary [--locale=en|es] [--path=…] [--dry-run] [-v]` lee `database/seeders/data/stop/{idioma}/{slug}.txt` (una palabra por línea) y **solo añade** palabras nuevas como aprobadas: lo que ya existe en esa categoría e idioma (curado, con traducción, rechazado por la moderación, pendiente o borrado) no se toca, así que es seguro y repetible. Las líneas con símbolos o más de 80 caracteres se descartan y se cuentan. Los archivos (~1.600 palabras: animales, frutas, colores, profesiones, objetos, ciudades, países y nombres) salen de WordNet 3.0, MCR 3.0 (español), `dariusk/corpora` y NLTK `names`, filtrados por frecuencia y **revisados a mano** (`build/exclude.txt`: sin ofensivas, razas, nombres históricos ni sustantivos genéricos); licencias en `data/stop/NOTICE.md`. No llevan traducciones ni nombres en español (no hay fuente fiable). Necesita que las categorías existan: primero `php artisan db:seed --class=StopDictionarySeeder` (si no, el comando lo avisa como «categorías inexistentes» y no añade nada). Se corre una vez tras el despliegue y cada vez que se amplíen los archivos; el resultado queda en el registro de comandos. El tamaño del diccionario sigue visible en `stop:report`.
- **¡STOP! sin basura:** además de tener todas las casillas llenas, ninguna respuesta del jugador puede ser ya inválida de forma segura (otra letra distinta de la de la ronda, o una palabra rechazada por el diccionario): si no, `STOP_INVALID_ANSWERS` (422). Las palabras desconocidas sí valen (el diccionario es corto). Cierra el truco de rellenar «zzz» para cortar la ronda a los demás.
- **Rendimiento del motor:** el cierre de ronda actualiza las respuestas por lotes (un UPDATE por combinación de estado, motivo y puntos, no uno por respuesta); guardar una respuesta toma un bloqueo **compartido** de la ronda (los jugadores no se serializan entre sí; ¡STOP! y el cierre siguen tomando el exclusivo) y ya no lee la fila antes de escribir.
- **Partidas que no se atascan:** si a mitad de partida no quedan categorías suficientes (se desactivaron), la partida termina con la clasificación actual en vez de quedar atascada. Si nadie contesta `STOP_AFK_ROUNDS` (2; 0 lo apaga) rondas seguidas, la partida se **cancela** (no cuenta como terminada en el informe de balance). El watchdog solo ignora en silencio `STOP_GAME_NOT_PLAYING` y `STOP_NOT_YET_CLOSABLE`; cualquier otro error de reglas cuenta como error y queda en el log.
- **Sala de espera por tiempo real:** `stop.players.changed` (canal `stop.game.{id}`) lleva la lista `[{user_id, name}]` cuando alguien entra o sale (cabe de sobra en 10 KB con 50 jugadores), y el sondeo de la sala de espera baja de 4 s a 15 s. Salir de una sala también actualiza el contador del lobby (antes se quedaba con el número viejo).
- **Texto de otros jugadores:** en la revisión, una palabra prohibida (`STOP_BLOCKED_WORDS`, lista separada por comas, vacía por defecto; cuenta como inválida, razón `blocked_word`) o un texto desconocido que no parece una palabra (números, enlaces, frases) se muestra como `•••` a los demás; su autor siempre ve el suyo. No hay botón de reportar: queda pendiente.
- **Consultas:** la búsqueda del lobby por anfitrión usa una subconsulta por sala (clave primaria de `users`) en vez de recorrer los usuarios con un `LIKE`; invitar por nombre prueba primero el nombre exacto (índice) y solo si falla compara sin distinguir mayúsculas; la elegibilidad de votantes ya no carga cada respuesta histórica de la palabra (autores distintos y las 20 partidas más recientes del votante).
- **Tiempo real, mensajes livianos:** Reverb corta los mensajes a 10 KB (`REVERB_MAX_REQUEST_SIZE`) y la revisión de una ronda con 8 jugadores y 6 categorías ya pesa unos 10 KB (50 jugadores, ~59 KB). Por eso `stop.round.closed` solo lleva `{round_id, number}` y `stop.game.finished` va vacío: el cliente pide el estado completo por HTTP (`GET /stop/games/{id}`) con un desfase al azar de hasta 1,5 s. El cliente también resincroniza al reconectar el canal y poco después del vencimiento de la ronda, y un resync no pisa lo que se está escribiendo.
- **Puntuación negativa:** la penalización de STOP puede dejar una ronda en negativo; `total_score` admite signo.
- **Sin dinero:** no hay cuotas ni premios. Eso queda sujeto a la revisión legal de la sección 5.

Juego de habilidad en tiempo real: sale una letra, todos escriben una palabra por categoría y se puntúa por palabras válidas, únicas y rapidez. No hay azar en el resultado, solo en la letra inicial, que es igual para todos.

## 1. Mecánica de una ronda

1. El servidor elige una **letra** y entre 5 y 8 **categorías**.
2. Cuenta regresiva de 3 s y arranca el reloj de ronda (60–90 s).
3. Cada jugador escribe una palabra por categoría. Las respuestas se guardan en servidor mientras se escriben, para sobrevivir a desconexiones.
4. La ronda termina cuando:
   - un jugador pulsa **¡STOP!** (solo con todas las categorías llenas), o
   - se agota el reloj.
   Tras STOP, los demás tienen 5 s de gracia.
5. **Validación** de cada respuesta (sección 3).
6. **Puntuación** y ranking de la ronda; después, la siguiente. Una partida tiene entre 5 y 10 rondas.

### Puntuación por categoría

| Caso | Puntos |
|---|---|
| Palabra válida y única | 100 |
| Palabra válida repetida con otro jugador | 50 |
| Palabra válida y nadie más respondió esa categoría | 150 |
| Vacía o inválida | 0 |
| Bonus al primero en pulsar STOP con todo válido | +25 |
| Penalización por STOP con respuestas inválidas | −25 |

Los valores son configurables por sala.

## 2. Modos de juego

| Modo | Funcionamiento | Objetivo |
|---|---|---|
| Clásico | 5–10 rondas, gana el mayor puntaje total | Modo base |
| Duelo 1v1 | Emparejado por nivel (ELO), 3 rondas | Retención diaria y ranking |
| Torneo por eliminación | 16–64 jugadores; el último de cada mesa sale | Premios y eventos |
| Equipos / Clanes | Los puntos de cada miembro suman al equipo (p. ej. agencia vs agencia) | Viralidad y red comercial |
| Relámpago | 30 s por ronda, pocas categorías | Móvil, partidas rápidas |
| Difícil | Letras raras (K, Ñ, X, W) y categorías complejas | Jugadores avanzados |
| Temático | Categorías de fútbol, música, país o marca | Patrocinadores |
| Diario | Misma letra y categorías para todos; ranking del día | Hábito y retorno |
| Anfitrión en vivo | Un presentador elige categorías y comenta en directo | Streaming y regalos |
| Sala privada | Acceso por código | Crecimiento orgánico |

## 3. Validación de respuestas

Es la parte crítica del diseño. Se aplica en capas:

1. **Normalización:** minúsculas, sin tildes, sin espacios dobles.
2. **Regla de letra:** la palabra debe empezar por la letra de la ronda.
3. **Diccionario por categoría:** si está, es válida de inmediato.
4. **Votación de jugadores:** si no está, los demás la votan durante 5 s; mayoría simple la valida.
5. **Aprendizaje:** una palabra aprobada varias veces entra al diccionario; una rechazada varias veces se veta.
6. **Moderación:** los casos disputados recurrentes pasan a una cola de revisión del administrador.
7. **Antifraude:** respuestas copiadas, bots, tiempos imposibles y colusión entre cuentas.

La votación excluye a quien escribió la palabra y se descarta si participan menos de N jugadores (configurable).

## 4. Arquitectura propuesta

Nuevo dominio `app/Domains/Games/Stop`, con la misma estructura que Trivia ([TRIVIA_ARCHITECTURE.md](TRIVIA_ARCHITECTURE.md)).

- **Modelos:** `StopRoom`, `StopGame`, `StopRound`, `StopAnswer`, `StopCategory`, `StopWord` (diccionario), `StopScore`, `StopSkillRating`.
- **Servicios:** motor de juego, puntuación, validación, ranking, premios y reembolsos.
- **Eventos (websocket):** `RoundStarted`, `StopPressed`, `RoundValidated`, `ScoreUpdated`, `GameFinished`.
- **Reutilización:**
  - `SkillRatingService` para el ELO.
  - `PrizeDistributionService` para repartir premios.
  - `TriviaRoomRefundService` como modelo del reembolso.
  - Salas con equipos, billetera y reacciones de la sala en vivo.
- **Estado de la ronda** en Redis con temporizadores del lado del servidor; respuestas persistidas en base al validar.
- **Concurrencia de STOP:** se resuelve en servidor con orden estricto (operación atómica en Redis), para que dos pulsaciones casi simultáneas tengan un único ganador.
- **Frontend:** página `Games/Stop/Game` con tablero de categorías, cuenta regresiva y vista de revisión con votación.

## 5. Monetización

- Cuota de inscripción en Clásico, Duelo y Torneo, con comisión de la casa; el resto va a premios.
- Salas patrocinadas en modo Temático.
- Cosméticos (marcos, avatares) sin ventaja de juego.
- Pase de temporada con ligas.
- Power-ups solo en modos casuales, nunca en torneos con premio.

> **Aviso legal:** torneos de habilidad con cuota y premio en efectivo pueden estar regulados como concursos o apuestas según el país. Requiere revisión legal antes de activar premios en dinero. La alternativa segura es empezar con premios fijos o patrocinados.

## 6. Plan por fases

| Fase | Alcance |
|---|---|
| 1 (MVP, 3–4 semanas) | Clásico y Sala privada; validación por diccionario y votación; premios en la billetera |
| 2 | Duelo con ELO, Diario y Relámpago |
| 3 | Torneos, Equipos y Temático patrocinado |
| 4 | Anfitrión en vivo y regalos virtuales |

## 7. Riesgos

- **Diccionario en español:** sembrarlo con calidad es la tarea más laboriosa.
- **Trampas:** bots que consultan diccionarios y colusión; requiere tiempo mínimo por ronda y detección de patrones.
- **Latencia y justicia del STOP:** ver concurrencia en la sección 4.
- **Legal:** ver aviso de la sección 5.

## 8. Decisiones abiertas

1. ¿Se arranca con el MVP de la Fase 1 (Clásico con premios en la billetera)?
2. ¿Los primeros torneos llevan cuota y premio en dinero, o son gratuitos con premios patrocinados mientras se valida lo legal?

## Diccionario base (inglés + traducción al español)

- `php artisan db:seed --class=StopDictionarySeeder` siembra 8 categorías (animal, país, ciudad, nombre, fruta/verdura, color, objeto, profesión) y ~500 palabras en inglés con su traducción en `stop_words.translation_es` (y `stop_categories.name_es`). Datos en `database/seeders/data/stop_dictionary_en.php`.
- Es idempotente y no revive palabras que la moderación rechazó.
- La revisión de la ronda muestra la traducción junto a cada palabra; el nombre de la categoría sale en ambos idiomas.
- El juego es en inglés: se quitó la Ñ de las letras difíciles. Un diccionario en español sería un segundo juego de datos (y la Ñ volvería).
- Cobertura parcial: letras raras (Q, X, Z, K...) tienen pocas palabras; lo que falte cae en la política de palabras desconocidas.

## Idioma de la sala

- Cada sala juega en un idioma (`stop_rooms.locale`, por defecto `en`); cada palabra del diccionario también lleva `locale` (única por categoría + idioma + palabra). La letra inicial depende del idioma, por eso la traducción no sirve para validar: cada idioma tiene su diccionario, moderación y votación.
- Las categorías se comparten (nombre en `name` y `name_es`).
- Letras por idioma en `config/stop.php` (la Ñ solo en `es`). Idiomas habilitados: `STOP_LOCALES` (por defecto solo `en`); activa `es` únicamente cuando exista su diccionario.
- La traducción al español de las palabras en inglés es solo ayuda visual en la revisión (salas `en`).

## Diccionario en español

- `StopDictionarySeeder` siembra también el español (`database/seeders/data/stop_dictionary_es.php`, ~550 palabras sin traducción, con la Ñ). Mismas categorías por slug; las palabras se guardan con `locale = 'es'`.
- `STOP_LOCALES` ahora vale `en,es` por defecto: **hay que correr el seeder antes de crear salas en español** (sin diccionario todo cae en la política de palabras desconocidas).
- En salas en español la categoría se muestra con su nombre en español.
- Cobertura parcial en letras raras (K, Q, W, X, Y, Z, Ñ). Pendiente: revisión por hablantes nativos y ampliar con listas más grandes.

## Votación y moderación de palabras

- Una palabra fuera del diccionario se registra como `pending` al cerrar la ronda (`StopWordModerationService`).
- En la revisión, los demás jugadores que la vieron la votan (👍/👎; el autor no vota; un voto se puede cambiar). Con `STOP_VOTES_TO_DECIDE` votos (3 por defecto) y la parte contraria en la mitad o menos, queda `approved` o `rejected` para las siguientes partidas.
- **Los votos no cambian los puntos de la ronda ya cerrada** (difiere del diseño original de votar 5 s antes de puntuar): alimentan el diccionario. Con la política `pending` la palabra puntúa 0 hoy y vale mañana si se aprueba.
- Los administradores deciden desde `/stop/admin/words` (cola con votos) sin esperar votos.
- Salas con pocos jugadores pueden no alcanzar el umbral: la cola de admin cubre ese caso.

## Menú y diseño

- El menú lateral muestra "Stop" (Jugar y, para admin, Moderar palabras) solo cuando `STOP_ENABLED=true`.
- Las pantallas usan `StopPage`/`StopPanel`/`StopTimer` (`Components/games/Stop`): tema oscuro propio, repone los bordes de Tailwind (la app corre sin preflight) y anula los márgenes de Bootstrap 4, igual que el tema arcade de Trivia. El temporizador es una barra con rol `timer` y la revisión conserva el foco visible.

## Endurecimiento de la votación

- **Salas pequeñas:** el umbral baja al número de votantes posibles de la partida (jugadores menos autores), con mínimo 2 votos. Los votos se acumulan entre partidas, así que una palabra sigue pudiendo decidirse.
- **Cuentas múltiples (mitigación, no solución):** quien escribió la palabra en cualquier partida no puede votarla; la cuenta debe tener `STOP_VOTE_MIN_ACCOUNT_AGE_HOURS` (24 h); tope de `STOP_VOTE_MAX_PER_DAY` votos (100) al día (cambiar un voto no cuenta). No detecta a dos personas reales coludidas ni a cuentas viejas coordinadas.
- **Aviso al admin:** el ítem "Moderar palabras" del menú muestra un badge con las palabras pendientes.

## Robustez (barrido, lote y límites)

- **`stop:sweep`** (cada minuto, también en el panel de Jobs; no hace nada con `STOP_ENABLED=false`): cierra rondas vencidas cuyo job se perdió, avanza partidas paradas tras la revisión y cancela salas en espera más de `STOP_WAITING_TTL_MINUTES` (60). Respeta 15 s de cortesía para no pisar al job normal; todo es idempotente.
- **Validación por lote:** `StopAnswerValidator::validateMany` resuelve todas las respuestas de la ronda con **una** consulta al diccionario (antes una por respuesta, dentro del bloqueo de la ronda). La comparación es exacta (sin la coincidencia sin distinguir mayúsculas/tildes de MySQL).
- **Salas:** el anfitrión se une dentro de la misma petición que crea la sala; los códigos usan un alfabeto sin caracteres ambiguos y reintentan si chocan; `join` y `store` tienen límite de 20/min.

## Rondas jugables y pruebas del cliente

- **Letra y categorías juntas:** al iniciar una ronda se elige primero una letra con cobertura: solo cuentan las categorías con al menos `STOP_MIN_WORDS_PER_LETTER` (2) palabras aprobadas para esa letra en el idioma de la sala. Con el diccionario base, ninguna ronda sale sin palabras posibles. Si el diccionario aún no alcanza para ninguna letra (p. ej. uno vacío), cae al sorteo libre.
- **Frontend:** `useStopGame` tiene pruebas de Vitest (carga, guardado con debounce, STOP, eventos de websocket, votos, resincronización y limpieza al desmontar).

## Informe de balance

`php artisan stop:report [--days=30] [--json]` resume las partidas terminadas: partidas y jugadores, rondas con ¡STOP! (tasa, tiempo medio, bonus/penalización), calidad de las respuestas (casillas rellenas, % desconocidas e inválidas, por razón), reparto de puntos de las válidas, tablas por letra y por categoría, las palabras desconocidas más escritas (candidatas al diccionario) y el estado del diccionario por idioma. Con ≥20 partidas terminadas añade alertas (muchas palabras fuera del diccionario, pocas casillas rellenas, nadie usa ¡STOP!, demasiadas penalizaciones, letras con diccionario corto, cola de moderación grande). Los umbrales son iniciales: ajústalos con datos reales.

El estado de la partida (`GET /stop/games/{id}`) solo incluye `my_votes` de las palabras de la revisión actual.

## Lobby de salas públicas

- `/stop` lista las salas **públicas** en espera (título, anfitrión, idioma, jugadores/máximo, rondas, segundos) y se mantiene al día en tiempo real (ver abajo); `GET /stop/lobby[?q=&locale=&page=&per_page=]` devuelve una página (12 por defecto, máximo 30) con `meta {page, per_page, total, last_page}`; `q` busca (sin distinguir mayúsculas, `%` y `_` se toman literales, máx. 40 caracteres) en el título y en el usuario del anfitrión, y `throttle:stop-lobby` (90/min por jugador) lo acota. Una página inexistente devuelve la última. El filtro y el total solo cuentan salas públicas en espera con sitio (o en las que ya estás); nunca las privadas. En la pantalla, los avisos en vivo solo añaden salas nuevas en la primera página sin filtros; con búsqueda, idioma o página > 1 solo actualizan o quitan las que ya se ven, y el sondeo de respaldo reconcilia el resto. El anfitrión se muestra solo por su nombre de usuario. Entrar sin código: `POST /stop/games/{id}/join`. Las salas llenas no se ofrecen salvo a quien ya está dentro ("Volver").
- Las salas **privadas** nunca aparecen y responden 404 al intento de entrar por id: solo se entra con el código. Al crear sala (admin) se elige Pública/Privada.
- En la sala de espera el anfitrión ve el código para invitar (los demás no) y es el único con el botón de empezar.
- **Invitaciones directas:** el anfitrión invita por nombre de usuario desde la sala de espera (`POST /stop/games/{id}/invitations {username}`, `throttle:stop-invite` 10/min). Solo el anfitrión y solo mientras la sala espera; no a uno mismo ni a quien ya está dentro; máximo `STOP_MAX_INVITATIONS_PER_GAME` (20) por sala; reinvitar a quien ya tiene una pendiente no repite el aviso (y a quien aceptó pero salió de la sala se le reabre la invitación y se le avisa), y quien **rechaza no puede ser reinvitado** a esa sala. Funciona también en salas **privadas**: el invitado la ve en su panel «Invitaciones» de `/stop` (`GET /stop/invitations`, también en la propiedad `invitations` de la página) y la acepta (`POST /stop/invitations/{id}/accept`, entra aunque sea privada) o rechaza (`.../decline`). La invitación no lleva el código de la sala, y nadie más puede verla, aceptarla ni rechazarla (404); la sala privada sigue sin salir en el lobby ni por id. Caduca sola cuando la sala empieza, se cancela o vence su espera (`status = expired` al intentar aceptarla). Además se crea una notificación interna `STOP_INVITATION` (campana y Reverb; no va a Telegram); si falla, la invitación sigue en pie. Tabla `stop_invitations` (única por sala e invitado). Métrica: `php artisan stop:report` y su JSON incluyen `invitations {sent, by_status, acceptance_rate}` (solo cuentas, nunca quién invitó a quién).
- **Tiempo real:** el lobby escucha el canal privado `stop.lobby` (cualquier usuario autenticado mientras `STOP_ENABLED`) y el evento `stop.lobby.changed`: `upsert` con el resumen público de la sala (título, idioma, anfitrión, jugadores/máximo, rondas, segundos; nunca el código) cuando alguien entra, y `remove` con solo el `game_id` cuando la partida empieza o se cancela por inactividad. De las salas privadas no sale ningún aviso. El cliente aplica el aviso a su lista con las mismas reglas que el servidor (más nuevas primero, máximo 30, una sala llena solo se muestra a quien ya está dentro), así que no hay una consulta por cada cambio.
- **Respaldo:** si Reverb falla el aviso se pierde pero la acción (entrar, empezar) sigue; por eso el cliente sondea `GET /stop/lobby` cada 10 s hasta confirmar la suscripción y cada 30 s después, y la consulta completa se repite al suscribirse y en cada reconexión.

## Idiomas de la interfaz y de los mensajes

- **Errores del servidor:** `StopException` usa códigos (`STOP_ROOM_FULL`…) traducidos en `lang/es/errors.php` y `lang/en/errors.php` (los verifica `check:domain-error-translations`). El manejador global los devuelve a los clientes JSON como `{success:false, error_code, message}` ya traducidos al idioma de la aplicación; los controladores de Stop ya no capturan ni formatean excepciones.
- **Interfaz:** `composables/games/stop/stopText.ts` (es/en) con el idioma de la aplicación (`uiLocale`, enviado por el servidor). Una prueba comprueba que ambos idiomas tienen las mismas claves y parámetros. Las ayudas en español (nombre de categoría y traducción de la palabra) solo salen en la interfaz en español.
- **No confundir:** el idioma de la interfaz es el de la aplicación; el idioma de la *sala* (`en`/`es`) decide el diccionario del juego.
- **Fuera de alcance:** el menú lateral (títulos "Stop / Jugar / Moderar palabras") sigue el mecanismo del resto del menú, que no está traducido. La aplicación no tiene selector de idioma por usuario: sigue `APP_LOCALE`.

## Privacidad y límites (auditoría de fugas)

- **Nombre visible:** `StopDisplayName` muestra el *usuario* (o el nombre de pila), nunca nombre y apellido reales, en el lobby y en las partidas. Las salas públicas las ve cualquiera con sesión.
- **Lobby acotado:** solo salas con menos de `STOP_WAITING_TTL_MINUTES` de antigüedad (aunque `stop:sweep` no corra), consulta limitada a 60 partidas y `throttle:stop-lobby` (30/min por usuario).
- **Salas abiertas por anfitrión:** máximo `STOP_MAX_OPEN_ROOMS_PER_HOST` (3) en espera a la vez; evita inundar el lobby. Error `STOP_TOO_MANY_OPEN_ROOMS` (429).
- **Ya cubierto antes:** respuestas ajenas solo tras cerrar la ronda; código de invitación solo para el anfitrión; salas privadas ocultas (404 al entrar por id); canal privado solo para jugadores y anfitrión.

## Correcciones de la auditoría (1ª tanda)

- **Sala cancelada:** `Play.vue` tiene panel propio (antes pantalla en blanco).
- **Barrido:** `stop:sweep` cancela con un `UPDATE ... WHERE status = 'waiting'`; una partida que empezó entre la lectura y la cancelación ya no se toca.
- **Cancelar y salir:** `POST /stop/games/{id}/cancel` (solo anfitrión, sala en espera) y `POST /stop/games/{id}/leave` (jugador; el anfitrión no sale, cancela). Cancelar libera el cupo de `STOP_MAX_OPEN_ROOMS_PER_HOST`.
- **Sala de espera:** se resincroniza cada 4 s (15 s una vez empezada la partida); `GET /stop/games/{id}` tiene `throttle:stop-state` (60/min por usuario).
- **Tiempo mínimo para ¡STOP!:** `STOP_MIN_SECONDS_BEFORE_STOP` (8 s desde que arranca el reloj). El servidor responde `STOP_TOO_EARLY`; el botón se habilita con `stop_allowed_at_ms` del estado de la ronda.

## Reintentos y cola dedicada de los jobs

- `CloseStopRound` y `AdvanceStopGame`: 3 intentos con espera de 1 y 3 s. Una excepción inesperada (deadlock, conexión) se relanza para que la cola reintente; antes se tragaba y la ronda esperaba al barrido. Las negativas de reglas (`StopException`: "aún no toca", "ya avanzó") siguen siendo un final normal sin reintento. Agotados los intentos se registra `Log::critical` y `stop:sweep` retoma la partida. Ambos jobs son idempotentes, así que reintentar es seguro.
- **Cola propia (por defecto):** los jobs van a la cola `stop` (`STOP_QUEUE`, vacía = `default`). En producción la atiende el servicio `queue-stop` (`STOP_WORKERS`, 2 réplicas; los jobs son idempotentes, así que varias son seguras) y, de respaldo y en primer lugar, el worker general; los de dev/hybrid ya atienden `stop`. Así un atraso de otros jobs (p. ej. Bingo) no retrasa el cierre de las rondas ni se serializa con ellas. Tras desplegar: `docker compose up -d queue queue-stop`. La salud (`stop:health`) mide solo esa cola.
- Límite conocido: si el despacho del siguiente job falla *después* de cerrar la ronda, el reintento ve la ronda ya cerrada y no lo repite; `stop:sweep` (cada minuto, tras 15 s de holgura) lo recupera.

## Tope de palabras pendientes

- La cola de moderación ya no se llena con basura: al cerrar una ronda, las palabras desconocidas se registran con `registerUnknownBatch`.
  - **Forma:** solo letras, espacios o guion; 2 a 40 caracteres y hasta 3 palabras (sin números ni direcciones).
  - **Por ronda:** como máximo `STOP_MAX_NEW_WORDS_PER_ROUND` (8) palabras *nuevas*; las que ya estaban en la cola no gastan cupo.
  - **Por idioma:** como máximo `STOP_MAX_PENDING_WORDS` (500) pendientes a la vez; cada idioma tiene su cupo.
- Lo que no entra a la cola no pierde nada: su respuesta queda en revisión sin puntos, igual que antes; solo no se puede votar. Se deja un `Log::info` con cuántas se descartaron.
- Límite conocido: un grupo puede seguir llenando el cupo con palabras con forma de palabra (p. ej. «asdfgh»), pero el daño queda acotado a 8 por ronda y 500 en total; un admin vacía la cola rechazando.

## Retención de datos (`stop:prune`)

- **Qué borra (diario, entrada en el panel de tareas vía `ScheduledCommandSeeder`):**
  - Salas `finished` o `cancelled` sin cambios desde hace más de `STOP_RETENTION_GAMES_DAYS` (90), con sus partidas, jugadores, rondas y respuestas. Se borra de abajo hacia arriba y con subconsultas, sin depender del borrado en cascada de la base. Incluye las salas con borrado lógico.
  - Palabras `pending` sin ningún voto con más de `STOP_RETENTION_PENDING_WORDS_DAYS` (60) días.
- **Qué no toca:** salas en espera o en juego (de eso se ocupa `stop:sweep`), palabras aprobadas o rechazadas y palabras pendientes con votos.
- **Por tandas:** `STOP_RETENTION_CHUNK` (500) salas y 500 palabras por ejecución, para no bloquear tablas; si hay más, las recoge la siguiente corrida.
- `php artisan stop:prune --dry-run` solo cuenta lo que se borraría.
- **Efecto en el informe:** `stop:report` solo ve las partidas que aún existen; con `--days=0` es «todo lo retenido». Con 90 días de retención la ventana por defecto (30 días) queda cubierta.
- **Al desplegar:** ejecutar `php artisan db:seed --class=ScheduledCommandSeeder` para que aparezca `stop:prune` en el panel.

## Salud y métricas (`stop:health`)

- **Comando cada 5 min** (entrada en el panel de tareas vía `ScheduledCommandSeeder`; `--json` para ver el detalle). Con alertas sale con error y deja un `Log::critical`, que recoge el monitoreo de logs; sin alertas dice «sin alertas».
- **Qué mide:**
  - **En juego:** partidas, jugadores y salas en espera.
  - **Atascos:** rondas sin cerrar pasados `STOP_HEALTH_STUCK_SECONDS` (45) de su vencimiento (reloj o margen tras ¡STOP!), partidas que no avanzan tras la revisión y salas en espera que `stop:sweep` no canceló.
  - **Retraso de cierre (última hora):** media, p95 y máximo de segundos entre el vencimiento y el cierre real. Alerta si p95 supera `STOP_HEALTH_CLOSE_P95_SECONDS` (10): señal de que la cola de jobs va con retraso.
  - **Cola:** tamaño de la cola de Stop (`STOP_QUEUE`, o `default`); alerta sobre `STOP_HEALTH_QUEUE_BACKLOG` (50). Si el driver no informa el tamaño, no alerta.
  - **Moderación:** pendientes por idioma frente al tope; alerta al 90 %.
- `GET /stop/admin/health` (solo admin/superadmin) devuelve el mismo informe en JSON, para un panel.
- Distinto de `stop:report`, que mide el *balance del juego* (uso de ¡STOP!, diccionario) y se consulta a mano.
- **Al desplegar:** `php artisan db:seed --class=ScheduledCommandSeeder` para que aparezca en el panel.

## Revisión en caché (rendimiento)

- Al cerrarse una ronda cada jugador pide su estado (hasta 50 a la vez). La parte común de la revisión (totales, palabras pendientes, respuestas ajenas ya enmascaradas) se arma una vez y se comparte `STOP_REVEAL_CACHE_SECONDS` (2 s; `0` la apaga). Lo propio de cada jugador (su texto original, sus votos, sus reportes) se consulta aparte y nunca sale del caché de otro.
- Al reportar una respuesta se descarta la caché de esa ronda, para que lo que se oculta por reportes se oculte ya.
- El lobby no se cachea a propósito: «sala llena salvo para quien ya está dentro» depende del usuario, y ya va paginado y con avisos en tiempo real fusionados.

## Cachés del lobby y de la cobertura de letras

- **Lobby (`GET /stop/lobby` y la página de inicio):** quien no está dentro de ninguna sala en espera (casi todos) recibe la misma lista, guardada `STOP_LOBBY_CACHE_SECONDS` (3 s; 0 la desactiva). Antes cada sondeo eran ~6 consultas por espectador. La clave incluye idioma, búsqueda, página y tamaño de página. Quien SÍ está dentro de una sala en espera no la comparte: ve además sus salas aunque estén llenas y lleva `mine`, así que recibe la lista exacta de siempre (una consulta barata decide el camino). Solo contiene salas públicas, igual para todos. Mientras tanto el lobby se mantiene por tiempo real; una sala nueva o llena tarda como mucho esos segundos en reflejarse en el sondeo.
- **Cobertura de letras (inicio de ronda):** qué categorías tienen palabras suficientes para cada letra se calculaba con un `GROUP BY` en cada ronda, con la partida bloqueada (6 ms con 2 000 palabras, 41 ms con 20 000, 188 ms con 120 000). Ahora se guarda `STOP_LETTERS_CACHE_SECONDS` (600 s; 0 la desactiva) por idioma, mínimo de palabras y conjunto de categorías activas. Una palabra recién aprobada o importada tarda como mucho ese tiempo en contar para elegir letra; si no ha pasado, la ronda sale igual de jugable, solo con una letra menos de candidatas.
## Avisos en vivo por cola propia

- Los avisos de ronda empezada, ¡STOP!, ronda cerrada, fin de partida, lista de jugadores, revancha y lobby **ya no se publican en Reverb dentro de la petición o el job que los origina** (¡STOP!, entrar y salir esperaban hasta 5 s si Reverb iba lento y, si fallaba, el aviso se perdía). Ahora son `ShouldBroadcast` en la cola `stop-events` (`STOP_BROADCAST_QUEUE`), con 3 intentos y espera de 1 s y 3 s.
- **Orden:** los atiende UN solo worker (`queue-stop-events`, `--sleep=0.1`). Una cola con un consumidor es FIFO: los avisos llegan en el orden en que se generaron. No subas sus réplicas. Si cae, el worker general la atiende en primer lugar como respaldo.
- **Reloj del cliente:** `server_timestamp` se toma al publicar (no al crear el aviso): el cliente sincroniza su reloj con él y la cola añade un retraso entre ambos momentos.
- **Lista de jugadores juntada:** igual que el lobby (`STOP_LOBBY_COALESCE_SECONDS`, 1 s; 0 lo desactiva): el primer aviso de una ráfaga de entradas o salidas sale al instante y el resto se resume en un único aviso final (`PublishStopPlayers`) con la lista del momento. Antes, 50 entradas seguidas eran 50 avisos y 50 consultas de clasificación. Si alguna del grupo cambió el anfitrión, el aviso final lo conserva (`host_changed`).
- **Vuelta atrás sin tocar código:** `STOP_BROADCAST_QUEUED=false` los vuelve síncronos como antes. Los clientes ya se resincronizan por HTTP (cada 15 s y al volver a la pestaña) si pierden un aviso.
- Tras desplegar: `docker compose up -d queue queue-stop-events`.

## Estructura del código (refactor)

Sin cambios de comportamiento: se separaron las clases grandes en piezas con una sola responsabilidad. Las firmas públicas de `StopRoundService` y `StopStatePresenter` se mantienen.

- **Ronda:** `StopRoundService` (STOP, guardar respuesta, iniciar ronda; `closeRound` delega) · `StopRoundSelector` (letra y categorías jugables, con la caché de cobertura) · `StopRoundCloser` (cierre en fases: validar → consenso de palabras desconocidas → registrar pendientes → puntuar → guardar por lotes → sumar puntos; idempotente).
- **Presentación:** `StopStatePresenter` (snapshot y clasificación) · `StopRoundPresenter` (datos y tiempos de la ronda) · `StopRevealPresenter` (revisión de la ronda cerrada: parte común en caché + lo propio de cada jugador, privacidad de respuestas ajenas).
- **Partida e invitaciones:** `StopGameService::leave` se divide en `leavePlaying`/`leaveWaiting` y `advance` en `startNextRound`; `StopInvitationService::invite` en `resolveInvitee` y `storeInvitation`.
