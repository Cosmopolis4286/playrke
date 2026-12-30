# Inventario comparativo de frontends: Inertia y Nuxt

- **Fecha de revisión:** 2026-12-30
- **Rama base inspeccionada:** `master`
- **Decisión relacionada:** [ADR-001 — frontend oficial y estrategia móvil](ADR-001-FRONTEND-OFICIAL-Y-MOVIL.md)
- **Alcance:** inventario estático del árbol de archivos, rutas Laravel, páginas, clientes HTTP, autenticación, tiempo real y CI. No sustituye pruebas de ejecución ni auditoría visual en dispositivos.

## 1. Resultado ejecutivo

La inspección confirma que **Inertia es el frontend funcional y conectado al runtime Laravel**. Nuxt contiene una segunda implementación parcial de la experiencia jugador/admin, pero no existe una API Laravel equivalente para los endpoints que espera consumir ni integración de su build/tests en el CI principal.

| Indicador | Laravel + Inertia | Nuxt 4 |
|---|---:|---:|
| Componentes de página encontrados | 142 | 29 |
| Páginas Bingo | 19 | prototipo de lobby/juego |
| Páginas Trivia | 22 | no se identificó una implementación de páginas Trivia equivalente |
| Páginas Stop | 5 | no se identificó una implementación equivalente |
| Cobertura funcional principal | Rutas web Laravel con middleware y controladores existentes | Parcial; depende de endpoints `/api` que no aparecen en el API route file |
| CI principal | Build Vite, Vitest, typecheck y lint de cambios | No incluido |
| Pruebas E2E | No se identificó suite E2E Inertia en el árbol inspeccionado | Un spec Playwright de flujo de autenticación |

Los conteos son archivos de páginas en el árbol de Git, no número de URLs únicas ni medición de funcionalidades completas.

## 2. Frontend oficial: Laravel + Inertia

### Estructura y carga

- Las páginas están en `backend/resources/js/Pages/**/*.vue`.
- `backend/resources/js/inertia.ts` resuelve componentes mediante `import.meta.glob` y monta la aplicación Inertia/Vue.
- Laravel declara rutas web y sus controladores renderizan las páginas Inertia. Ejemplos verificados:
  - Bingo: `BingoGameController` renderiza `Games/Bingo/Game/Index` y `Games/Bingo/Lobby/Index`.
  - Salas de Bingo: `BingoRoomController` renderiza `Games/Bingo/Room/GameRooms` y `Games/Bingo/Room/Summary`.
  - Trivia: `TriviaGameController` renderiza lobby, juego, resultados y sala de espera.
  - Administración de Trivia: `TriviaRoomAdminController` renderiza crear, editar, listar y mostrar salas.
- Las rutas web están agrupadas desde `backend/routes/web.php`, con middlewares de sesión, verificación de correo, roles, permisos y activación de módulos.

### Cobertura por dominio

| Dominio | Páginas encontradas | Evaluación |
|---|---:|---|
| Bingo | 19 | Amplia: lobby, juego, cartones, salas, consola/presentador, historial, liga, juego responsable y reportes |
| Trivia | 22 | Amplia: lobby, espera, juego, resultados, práctica, reto diario, PvP, ranking, métricas y administración |
| Stop | 5 | Incluye juego, práctica/entrada y pantallas de administración |
| Wallet | 8 | Billetera, movimientos, depósitos, USDT y revisión administrativa |
| Perfil y seguridad | 7 | Perfil, seguridad de cuenta y componentes relacionados |
| Administración y Growth | 38 | Dashboards, roles, usuarios, KYC, operaciones y métricas |
| Otras áreas | Resto | Marketplace, pagos, notificaciones, directorio, landing, configuración y utilidades |

### Integración y calidad

- El workspace ejecuta el build con `pnpm --dir backend run build`.
- CI ejecuta Vitest y `vue-tsc --noEmit`, además de ESLint sobre archivos frontend modificados.
- Hay pruebas unitarias/componentes para Bingo, Trivia, Stop, wallet, perfil, seguridad y utilidades.
- La integración realtime está presente en composables y pruebas Inertia/Vue, por ejemplo `useTriviaRoomEcho.test.ts`, además de canales Laravel.
- El runtime oficial utiliza las rutas web Laravel y el estado de sesión de Laravel; no depende de un API móvil paralelo.

## 3. Frontend Nuxt: alcance real encontrado

### Estructura

- Nuxt 4 usa capas `shared`, `admin` y `player`, con Pinia, composables, layouts y servicios de Echo/Pusher.
- El árbol contiene 29 archivos de páginas. Se encontraron rutas en `frontend/pages` y también en `frontend/layers/*/pages`.
- Hay rutas duplicadas o solapadas, entre ellas lobby, juego por ID, perfil, historial y wallet del jugador. La precedencia y el comportamiento real de autoimport/routing deben verificarse antes de intentar consolidarlas.
- El layout de jugador y el de administración sí implementan sidebar móvil tipo drawer con overlay en pantallas pequeñas. Esto no demuestra que todos los componentes de página sean responsive ni que los flujos funcionen correctamente en móvil.

### Mapeo funcional

| Flujo | Nuxt encontrado | Equivalente Inertia/Laravel | Estado de Nuxt |
|---|---|---|---|
| Acceso/login/registro | `/player/auth/*`, `/admin/auth/*` | `/login`, `/register`, recuperación y verificación en `routes/auth.php` | Contrato HTTP no alineado; no migrar |
| Lobby Bingo | `/player/lobby` y `/player/lobby` duplicado entre páginas/capas | `Games/Bingo/Lobby/Index`, `bingo-game-rooms.*` | UI parcial; cliente espera endpoints API no encontrados |
| Juego Bingo | `/player/game/:id` duplicado entre páginas/capas | `Games/Bingo/Game/Index`, `bingo.*` | No listo: el archivo contiene TODO de WebSocket y simulación local de números |
| Historial Bingo | `/player/history` | `Games/Bingo/MyGames` | Solapamiento; verificar contrato y cobertura antes de migrar |
| Wallet | `/player/wallet` | `Wallet/Index`, movimientos y depósitos | No reutilizar hasta alinear endpoints; operaciones financieras requieren contrato de servidor exacto |
| Perfil | `/player/profile` y `/Profile/Index` | `Profile/Index`, rutas `profile.*` | Parcial; avatar aparece como placeholder y preferencias con TODO |
| Administración | dashboard, customers, rooms, sellers, treasurers, reports, transactions, settings | Múltiples páginas `Pages/Roles/Admin`, dashboards por rol y pantallas de gestión | Cobertura parcial y modelos de rol distintos; no reemplaza el panel oficial |
| Trivia / Stop | No se encontró una cobertura de páginas equivalente en Nuxt | Módulos completos en Inertia | No hay nada que portar desde Nuxt en esta revisión |

### Bloqueos técnicos confirmados

1. **API inexistente para los endpoints esperados por Nuxt.** `backend/routes/api.php` declara explícitamente que solo contiene endpoints API puros y no define login de sesión ni rutas de juego. La autenticación real está en rutas web Laravel (`/login`, `/register`, `/logout`). Sin embargo, Nuxt usa `apiBase` con sufijo `/api` en su ejemplo de entorno y llama a `/auth/login`, `/auth/register`, `/auth/me` y `/auth/logout`.
2. **Contrato Bingo no coincide.** `useBingoApi` consume rutas como `/bingo/rooms`, `/bingo/rooms/:id/cards` y `/bingo/draw/:id/numbers`. Las rutas actuales del backend se definen como rutas web de Bingo (`bingo-game-rooms.*`, `bingo.*`, `bingo-card.*`, `bingo-rooms.*`); no se encontró ese API REST bajo `routes/api.php`.
3. **Autenticación duplicada/inconsistente.** `useApi` usa cookies, `credentials: include` y CSRF; `useAuth` crea un token de sesión placeholder cuando la respuesta no contiene token; `stores/auth.ts` persiste `auth_token` y `auth_user` en `localStorage`, y calcula `isAuthenticated` según ambos valores. Esto no es un contrato de token Bearer válido y puede dejar un estado local desincronizado de la sesión real.
4. **Juego Bingo no autoritativo.** `frontend/layers/player/pages/game/[id].vue` deja comentada la conexión WebSocket y simula números llamados mediante un intervalo local. Esa lógica no debe trasladarse a producción ni usarse como fuente de resultados.
5. **Administración y perfil con marcadores de prototipo.** El dashboard Nuxt conserva un bloque de actividad reciente placeholder; perfil del jugador contiene valores de estadísticas fijos, avatar placeholder y guardado de preferencias pendiente.
6. **CI no valida Nuxt.** El workflow principal instala dependencias/build/test/typecheck/lint del paquete `backend`; no instala ni compila `frontend`. Solo se encontró un spec E2E Playwright dentro de Nuxt y no está ejecutado por el CI principal.

## 4. Qué reutilizar, migrar o retirar

| Elemento Nuxt | Decisión | Motivo / acción |
|---|---|---|
| Ideas visuales, composición de cards, navegación y drawer móvil | **Referencia visual** | Revisar junto a la UI Inertia; reimplementar con componentes oficiales donde aporte valor |
| Layout player/admin | **Referencia, no migración directa** | Puede inspirar patrones responsive; validar navegación, permisos y accesibilidad en Inertia |
| Tipos TypeScript y contratos de dominio | **Revisar selectivamente** | Solo rescatar tipos que coincidan con respuestas reales Laravel y no dupliquen tipos existentes |
| Composables HTTP y autenticación | **No reutilizar** | Contratos API, CSRF y estado persistido no están alineados con la sesión Laravel real |
| Pantallas de lobby/juego Bingo | **No portar como lógica** | Requieren reemplazar endpoints y retirar simulación/realtime no conectado |
| Wallet y pagos | **No portar** | Requiere endpoints, permisos, validación y estados financieros autoritativos del backend oficial |
| Admin dashboard/gestión | **No reemplazar** | Inertia tiene mayor cobertura de roles, módulos y operaciones |
| Trivia y Stop | **Mantener en Inertia** | La implementación funcional inspeccionada está en el frontend oficial |
| Nuxt completo | **Mantener temporalmente aislado** | No borrar hasta completar matriz de dependencias, consumidores y decisión de retirada |

## 5. Riesgos y prioridades antes de PWA

### P0 — no llevar a producción móvil desde Nuxt

- No usar el token placeholder/localStorage como autenticación.
- No confiar en números, premios, balances o resultados generados en cliente.
- No implementar pagos/wallet desde el cliente Nuxt hasta definir un contrato real con backend.
- No habilitar caché offline de datos privados, partidas, saldos, pagos o resultados.

### P1 — consolidar Inertia

- Auditar cada flujo Inertia en viewport móvil (login, lobby, Bingo, Trivia, Stop, wallet, perfil).
- Validar navegación atrás/adelante, deep links web, reconexión Echo/Reverb, teclado virtual, orientación y safe areas.
- Añadir E2E sobre los flujos reales Inertia con el backend de pruebas.
- Revisar el bundle y carga diferida de páginas/juegos para móviles de gama baja.

### P2 — decidir retirada de Nuxt

- Identificar consumidores, despliegues, dominios, documentación y pipelines que dependan de `frontend/`.
- Comprobar si existe tráfico real en producción; el árbol Git no demuestra uso o ausencia de uso.
- Si no hay consumidor productivo y los elementos de referencia se han rescatado, proponer retirada en PR independiente, con rollback documentado.

## 6. Matriz de aceptación para la siguiente fase

| Área | Criterio verificable | Estado |
|---|---|---|
| Login/sesión | Sesión Laravel real en móvil; expiración, logout y CSRF probados | Pendiente |
| Lobby Bingo | Salas, filtros, estados vacíos/error y refresh real | Pendiente |
| Juego Bingo | Estado y sorteo solo desde servidor; Echo/Reverb reconecta correctamente | Pendiente |
| Trivia | Lobby, espera, PvP, juego y resultados en pantallas pequeñas | Pendiente |
| Stop | Crear/unirse/jugar/votar/resultados sin overflow ni controles pequeños | Pendiente |
| Wallet | Lectura y operaciones confirmadas por backend, sin optimismo financiero engañoso | Pendiente |
| Perfil | Avatar, seguridad, preferencias y sesiones desde rutas oficiales | Pendiente |
| Admin | Drawer, tablas, formularios y acciones críticas usables en móvil | Pendiente |
| PWA | Manifest, iconos, actualización segura y caché limitada al shell | No iniciado |
| Capacitor | Requisitos nativos definidos y pruebas en dispositivos reales | Diferido |

## 7. Fuentes de código inspeccionadas

- `backend/resources/js/inertia.ts`
- `backend/resources/js/Pages/`
- `backend/routes/web.php`, `backend/routes/auth.php`, `backend/routes/api.php`
- `backend/routes/modules/games.php`, `backend/routes/modules/games/bingo.php`, `backend/routes/modules/games/trivia.php`
- `backend/routes/modules/user-profile.php`, `backend/routes/modules/wallets.php`
- `backend/app/Http/Controllers/Games/Bingo/Game/BingoGameController.php`
- `backend/app/Http/Controllers/Games/Bingo/Room/BingoRoomController.php`
- `backend/app/Http/Controllers/Games/Trivia/Game/TriviaGameController.php`
- `backend/app/Http/Controllers/Games/Trivia/Room/TriviaRoomAdminController.php`
- `backend/package.json`, `.github/workflows/ci.yml`
- `frontend/nuxt.config.ts`, `frontend/package.json`, `frontend/pages/`, `frontend/layers/`
- `frontend/composables/useApi.ts`, `useAuth.ts`, `useBingoApi.ts`, `useWebSocket.ts`
- `frontend/stores/auth.ts`
- `frontend/layers/player/pages/lobby.vue`, `game/[id].vue`, `wallet.vue`, `profile.vue`
- `frontend/layers/admin/pages/dashboard.vue`, `rooms/index.vue`
- `frontend/tests/e2e/auth-flow.spec.ts`

**Limitación:** esta revisión es estática. No se ejecutaron ambos frontends, no se verificaron variables de producción ni se comprobó tráfico real o despliegue de Nuxt. Cualquier retirada requiere confirmar esos puntos primero.
