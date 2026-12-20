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
- **Confianza:** con bolas manuales el resultado depende del presentador; la mitigación es la trazabilidad (auditoría y repetición del sorteo) y que presente el anfitrión/creador de la sala o un admin. No hay deshacer: un error se corrige anulando el sorteo desde administración antes de que haya premios.
- **Jugadores en vivo:** reciben cada bola por el canal de la sala; la pantalla de juego muestra la pausa del presentador y sus avisos de texto (`BingoPresenterUpdated`).
- **Protecciones:** mínimo entre bolas (`bingo.host_min_gap_seconds`); la pausa descarta la bola pendiente. Por defecto la sala **espera indefinidamente** al presentador (`bingo.host_idle_auto_seconds = 0`): que el sistema sortee solo contradiría lo que se ve en cámara. Con un valor > 0 el servidor retoma el sorteo automático tras ese tiempo sin respuesta.
- **Transmisión (audio/video):** el presentador emite en YouTube, Twitch o Vimeo y pega el enlace en el formulario de la sala o, en vivo, en su consola (`live_stream_url`). Solo se aceptan enlaces reconocibles de esas plataformas (`BingoLiveStream`): se guardan en forma canónica y se incrustan con un host fijo, y la CSP limita `frame-src` a `youtube-nocookie.com`, `player.twitch.tv` y `player.vimeo.com`. Los jugadores ven el reproductor en la pantalla de juego y se actualiza al instante si el presentador lo cambia o lo quita. No se admiten URLs arbitrarias ni canales `@usuario/live` de YouTube (hay que pegar el enlace del directo).
- **Salas automáticas:** la plantilla automática tiene el mismo selector *Sorteo* y el enlace de transmisión; las salas que genera heredan `draw_pacing` y `live_stream_url`. El presentador es el anfitrión de la plantilla o, si no hay, el creador.
- **Fuera de alcance:** transmisión de audio/video propia dentro de la plataforma (WebRTC con un proveedor tipo LiveKit; requiere elegir proveedor y costo de infraestructura) y deshacer una bola.
