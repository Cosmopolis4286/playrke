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
- **Equidad:** el presentador marca *cuándo*, nunca *cuál*. Cada bola la elige el servidor con CSPRNG al pedirla y se emite a todos a la vez (`BingoNumberCalled`). Detección de ganadores, premios, jackpot y cierre son los mismos del modo automático.
- **Controles:** cantar siguiente bola (incluida la primera), pausar/reanudar (`BingoPresenterUpdated`) y avisos de texto a los jugadores (140 caracteres).
- **Protecciones:** mínimo entre bolas (`bingo.host_min_gap_seconds`, un doble clic no canta dos); si el presentador no responde en `bingo.host_idle_auto_seconds` (300 s) el servidor retoma el ritmo automático y avisa (`status: auto`), hasta que el presentador vuelva a pedir una bola; la pausa no corre ese reloj.
- **Fuera de alcance (fase 1):** emisión de audio/video del presentador (se puede acompañar con un stream externo), plantillas de salas automáticas con modo En Vivo, y mostrar a los jugadores el aviso/pausa en la pantalla de juego.
