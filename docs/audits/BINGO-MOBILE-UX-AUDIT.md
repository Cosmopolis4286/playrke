# Auditoría UX móvil de Bingo (Inertia)

- **Fecha:** 2026-12-30
- **Base inspeccionada:** `master` — `1f45bebfea596428d603a095f684ecab7e30c26e`
- **Alcance:** revisión estática de lobby/listado de salas, entrada a sala y pantalla de juego en `backend/resources/js` y sus hojas CSS.
- **Limitación:** no se ejecutó la aplicación en navegador ni en dispositivos físicos. Los hallazgos describen código y riesgos verificables; no equivalen a una prueba visual de todos los viewports.

## 1. Resumen ejecutivo

La experiencia de Bingo ya tiene una base responsive: el listado cambia columnas en 380 px, el header del juego tiene breakpoints, los cartones pasan a dos columnas y existen estados de reconexión de Echo/Reverb. No conviene rehacer la UI.

Las brechas prioritarias están en **accesibilidad táctil/teclado y densidad de controles**, más que en la ausencia total de responsive:

1. Las tarjetas de sala se comportan como controles clicables, pero están implementadas como `div` sin semántica de botón ni activación por teclado.
2. Varios controles secundarios quedan por debajo de un tamaño táctil cómodo: filtros de fecha (26×26 px), botones de tamaño de cartón (26×26 px), cerrar modal (26×26 px) y botones compactos del lobby.
3. La pantalla de juego conserva mucha información simultánea; en móviles estrechos es necesario validar legibilidad real de cartones, tablero, filtros y estados superpuestos.
4. El listado presenta un estado vacío genérico. El componente no distingue visualmente entre carga inicial, ausencia real de salas y error de consulta.
5. Hay que comprobar el comportamiento de foco, scroll y teclado virtual de los modales y del formulario de acceso privado en Safari iOS y Chrome Android.

## 2. Hallazgos por prioridad

### P1 — corregir antes de declarar Bingo móvil listo

#### BNG-MOB-01 — tarjetas de sala sin semántica/teclado

- **Archivo:** `backend/resources/js/Components/games/bingo/Room/GameRooms/BingoGameRoomCard.vue`
- **Evidencia:** el elemento raíz es un `div.rc` con `@click="handleClick"`; las salas cerradas reciben `tabindex="-1"`, pero las activas no declaran `role="button"`, `aria-label` ni manejadores Enter/Espacio.
- **Impacto:** el acceso depende del puntero/touch; lectores de pantalla y usuarios de teclado no reciben una acción claramente identificada.
- **Corrección propuesta:** usar un control semántico sin introducir botones interactivos anidados, o separar la superficie seleccionable de las acciones internas; añadir foco visible y pruebas de teclado.

#### BNG-MOB-02 — objetivos táctiles demasiado pequeños

- **Archivos:** `GameRoomsFilterBar.vue`, `CartonsToolbar.vue`, `CartonDetailModal.vue`, `LobbyHero.vue`.
- **Evidencia:** el filtro de fecha usa 26×26 px; los controles de tamaño de cartón usan 26×26 px; el botón cerrar del detalle del cartón usa 26×26 px. El lobby también tiene un control circular de 26×26 px.
- **Impacto:** aumenta la probabilidad de toques fallidos, especialmente con una sola mano.
- **Corrección propuesta:** llevar acciones frecuentes a un área táctil objetivo de al menos 44×44 px cuando el layout sea móvil; si un icono debe conservarse compacto, ampliar su hit-area mediante padding sin alterar la identidad visual.

#### BNG-MOB-03 — densidad y jerarquía visual en la barra de cartones

- **Archivo:** `backend/resources/js/Components/games/bingo/views/inGame/Cartons/CartonsToolbar.vue`.
- **Evidencia:** filtros con tipografía de 10 px y padding vertical de 3 px; contadores y leyenda usan tamaños de 7–10 px; la barra usa flex-wrap y varios grupos de controles.
- **Impacto:** la barra puede ocupar varias líneas y competir con el contenido del juego en viewports estrechos.
- **Corrección propuesta:** separar métricas de filtros, priorizar filtros de uso frecuente y permitir desplazamiento horizontal accesible cuando no quepan; aumentar tipografía y hit-area en móvil. Mantener los filtros existentes y sus contadores.

#### BNG-MOB-04 — estado vacío/carga/error del listado

- **Archivo:** `backend/resources/js/Pages/Games/Bingo/Room/GameRooms.vue`.
- **Evidencia:** cuando `filteredRooms.length` es cero, el template muestra «No hay salas disponibles». En esta página no se presenta un estado de carga inicial ni un mensaje de error/reintento diferenciado.
- **Impacto:** el usuario puede interpretar una respuesta vacía temporal o una consulta fallida como ausencia definitiva de salas.
- **Corrección propuesta:** modelar explícitamente loading, empty y error desde el composable/props existentes; añadir acción de reintento solo si el contrato actual permite recuperar la lista sin navegación completa.

### P2 — mejorar después de cerrar P1

#### BNG-MOB-05 — tarjetas de sala pequeñas en móviles medianos

- **Archivos:** `GameRooms.vue`, `BingoGameRoomCard.vue`.
- **Evidencia:** el grid usa columnas de 200–220 px; la tarjeta limita su ancho a 208 px. El breakpoint de 380 px cambia a columnas flexibles desde 160 px.
- **Impacto:** en móviles entre 381 y 639 px puede quedar una sola columna centrada aunque exista espacio para una composición alternativa; a 320–360 px la tarjeta puede comprimirse hasta 160 px.
- **Corrección propuesta:** validar 320, 360, 390, 430 y 600 px; decidir el cambio de una a dos columnas con pruebas visuales, no solo por cálculo CSS. No reducir el contenido esencial de premio, precio y estado.

#### BNG-MOB-06 — modales y teclado virtual

- **Archivos:** `BingoRoomInfoModal.vue`, `GameRoomsJoinByCodeModal.vue`, `CartonDetailModal.vue`.
- **Evidencia:** hay modales con ancho máximo y padding fijo; el formulario de acceso privado contiene dos inputs y acciones; el detalle del cartón centra un panel con padding de 20 px. La auditoría estática no confirma scroll interno, gestión de foco ni comportamiento con teclado móvil en todos los casos.
- **Corrección propuesta:** validar que el modal cabe con teclado abierto, que el contenido puede desplazarse, que el foco entra/sale correctamente y que el botón primario permanece alcanzable.

#### BNG-MOB-07 — reducción de movimiento y animaciones

- **Archivos:** `BingoGameRoomCard.vue`, `Game/Index.vue`, `DrawnBoard.vue`, `Cartons.vue`.
- **Evidencia:** existen animaciones de pulso/entrada y transiciones; algunas piezas respetan `prefers-reduced-motion`, pero hay animaciones de barra y estados que deben revisarse en conjunto.
- **Corrección propuesta:** aplicar una política consistente de movimiento reducido a animaciones no esenciales y comprobar que las animaciones frecuentes no degradan scroll/render en equipos modestos.

#### BNG-MOB-08 — tablero y cartones a 320 px

- **Archivos:** `DrawnBoard.vue`, `Cartons.vue`, `CartonCard.vue`.
- **Evidencia:** el tablero permite scroll horizontal de historial en móvil; la grilla de cartones se fija a dos columnas por debajo de 600 px y mantiene dos columnas también por debajo de 380 px. La tipografía compacta del cartón baja hasta 9–11 px en el modo pequeño.
- **Impacto:** la información puede ser difícil de leer o tocar en pantallas pequeñas, especialmente cuando hay varios cartones.
- **Corrección propuesta:** probar lectura a distancia normal, zoom del navegador, selección de cartón y detalle; evaluar una columna o selección enfocada de cartón como alternativa para 320 px si la legibilidad no alcanza.

## 3. Fortalezas que deben conservarse

- El listado y el juego ya limitan overflow horizontal a nivel de página.
- El grid de salas usa auto-fit y breakpoint explícito para 380 px.
- El header del juego adapta padding y wrapping hasta 380 px.
- El grid de cartones adapta dos columnas y reduce gaps en móviles.
- El tablero de números ofrece historial horizontal y anuncia la última bola con `aria-live`.
- La pantalla de juego contempla reconexión y resync del estado al reconectar Echo.
- Hay soporte parcial de `prefers-reduced-motion`.
- La identidad actual (fondos oscuros, azul/violeta y acento verde/azul) se conserva; no se propone un rediseño de marca.

## 4. Plan de implementación

| Orden | Trabajo | Criterio de aceptación |
|---|---|---|
| 1 | Semántica y teclado de tarjetas de sala | Operable con Tab, Enter y Espacio; foco visible; sin controles interactivos anidados |
| 2 | Hit-area móvil de controles compactos | Controles principales con área táctil de 44×44 px o equivalente |
| 3 | Barra de filtros de cartones | Filtros legibles y alcanzables sin overflow de página |
| 4 | Estados loading/empty/error del listado | Cada estado es distinguible y el error ofrece recuperación |
| 5 | Modales y formulario privado | Usables con teclado virtual y viewport bajo |
| 6 | Ajustes de densidad en tablero/cartones | Sin pérdida de información en 320–430 px |
| 7 | E2E responsive y regresión | Flujos lobby → sala → juego → reconexión cubiertos |

## 5. Matriz mínima de validación

- Viewports: 320×568, 360×800, 390×844, 430×932, 768×1024 y 1280×800.
- Navegadores: Safari iOS y Chrome Android; Chromium desktop como regresión.
- Estados: carga inicial, sin salas, error de consulta, sala activa, sala en progreso, sala privada, compra, sorteo activo, reconexión y partida finalizada.
- Interacciones: toque, teclado, lector de pantalla, zoom 200 %, orientación vertical/horizontal y teclado virtual.
- No validar solo screenshots: completar flujos y verificar que los datos del sorteo y los cartones siguen siendo autoritativos del servidor.

## 6. Archivos revisados

- `backend/resources/js/Pages/Games/Bingo/Room/GameRooms.vue`
- `backend/resources/js/Pages/Games/Bingo/Lobby/Index.vue`
- `backend/resources/js/Pages/Games/Bingo/Game/Index.vue`
- `backend/resources/js/Components/games/bingo/Room/GameRooms/BingoGameRoomCard.vue`
- `backend/resources/js/Components/games/bingo/Room/GameRooms/GameRoomsFilterBar.vue`
- `backend/resources/js/Components/games/bingo/Room/GameRooms/BingoRoomInfoModal.vue`
- `backend/resources/js/Components/games/bingo/Room/GameRooms/GameRoomsJoinByCodeModal.vue`
- `backend/resources/js/Components/games/bingo/Room/Lobby/LobbyHero.vue`
- `backend/resources/js/Components/games/bingo/Room/Lobby/LobbyCardsProgress.vue`
- `backend/resources/js/Components/games/bingo/views/inGame/GameHeader.vue`
- `backend/resources/js/Components/games/bingo/views/inGame/DrawnBoard.vue`
- `backend/resources/js/Components/games/bingo/views/inGame/Cartons.vue`
- `backend/resources/js/Components/games/bingo/views/inGame/Cartons/CartonsToolbar.vue`
- `backend/resources/js/Components/games/bingo/views/inGame/Cartons/CartonCard.vue`
- `backend/resources/js/Components/games/bingo/views/inGame/Cartons/CartonDetailModal.vue`
- `backend/resources/js/composables/games/bingo/game/useBingoGameEcho.ts`
- `backend/resources/js/composables/games/bingo/room/game-rooms/useGameRooms.ts`
- `backend/resources/css/games/bingo/bingo-game-rooms.css`
- `backend/resources/css/games/bingo/bingo-in-game.css`

**Conclusión:** no se recomienda rehacer Bingo ni introducir un frontend móvil separado. La siguiente iteración debe ser incremental, empezando por semántica/teclado, hit-areas y estados del listado. La validación visual y en dispositivos reales sigue pendiente.
