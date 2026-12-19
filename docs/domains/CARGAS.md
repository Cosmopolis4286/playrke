# Cargas — Transportistas vs Cazadores (diseño de dominio)

> Estado: **propuesta de diseño**, sin implementar. El código versionado prevalece sobre este documento. Complementa la infraestructura descrita en [GAME_ENGINE_PLAN](../product/GAME_ENGINE_PLAN.md) y el análisis económico en [ESTRATEGIA_ANALISIS](../product/ESTRATEGIA_ANALISIS.md) (secciones K, L, O y P). Este documento cubre lo que esos planes dejaron fuera: reglas, ruta, intercepción y roles.

## 1. Idea en una frase

Un **Transportista** intenta llevar una **Carga** por una **Ruta** de varias etapas; **Cazadores** intentan interceptarlo. En cada etapa el Transportista decide en secreto por dónde pasar, los Cazadores deciden en secreto dónde vigilar, y se revela a la vez. Antes de cada etapa el Transportista puede **retirarse** con lo acumulado.

## 2. Principio de diseño: habilidad, no azar

Los planes económicos mencionan "probabilidad de captura" como variable. **Este diseño la elimina como mecánica**: la captura nunca depende de un dado ni de un porcentaje del servidor, sino de que las decisiones secretas de los jugadores coincidan. Un valor que crece hasta que un evento aleatorio lo corta es el patrón de los juegos tipo *crash*, que muchas jurisdicciones tratan como juego de azar.

Límite honesto: una elección simultánea simple (como piedra-papel-tijera) tiene como equilibrio teórico jugar al azar. La habilidad real aparece al **leer patrones del rival, gestionar recursos y usar información parcial** (secciones 4 y 5). Si la simulación o los datos muestran que el resultado se reduce a una moneda, hay que reforzar esos elementos antes de lanzar con dinero real.

## 3. Reglas base (MVP)

**Participantes:** 1 Transportista + 2 a 6 Cazadores.

**Ruta:** 5 etapas. Cada etapa tiene 3 pasos posibles (A, B, C). Algunas etapas pueden tener pasos con atributos distintos (ver 4.2).

**Apuesta inicial (moneda real o ficticia según fase):**
- El Transportista aporta una **fianza** `S`.
- Cada Cazador paga una **entrada** `E`, que se suma al bote `P = n·E`.
- Ambos montos quedan en `WalletHold` (reserva) ligados a la `GameSession`.

**Desarrollo de cada etapa `k` (1..5):**
1. El Transportista puede **retirarse** (ver economía, sección 6) o continuar.
2. Si continúa, elige un paso en secreto. Cada Cazador elige en secreto un paso de vigilancia, con un límite de tiempo (p. ej. 15 s). Si alguien no elige a tiempo, se le asigna "sin vigilancia" (nunca un paso al azar).
3. **Revelación simultánea.**
   - Si algún Cazador vigilaba el paso del Transportista → **intercepción**: la partida termina y los Cazadores que acertaron se reparten el premio de intercepción.
   - Si nadie acertó → el Transportista avanza y se **desbloquea** más valor.
4. Al completar la etapa 5 → **entrega**: el Transportista cobra el máximo.

**Estados de la `GameSession`:** `WAITING` → `RUNNING` → `FINISHED` / `CANCELLED`, con resultado `DELIVERED`, `WITHDRAWN` o `INTERCEPTED`.

## 4. Elementos de habilidad

### 4.1 Historial visible
Tras cada etapa se revela qué pasos se eligieron. Los jugadores pueden detectar hábitos (un Transportista que siempre evita el paso A, un Cazador que siempre cubre el B). Esto premia observar y variar.

### 4.2 Pasos con riesgo y recompensa distintos
Los pasos no son equivalentes. Ejemplo: el paso **rápido** desbloquea más valor pero lo vigilan más Cazadores por defecto; el paso **seguro** desbloquea menos. Esto crea decisiones de riesgo/valor con sentido.

### 4.3 Recursos limitados
- Los Cazadores tienen **vigilantes finitos** (p. ej. 1 por etapa, o un presupuesto repartible entre pasos). Cubrir más pasos significa cubrir menos.
- El Transportista tiene **un señuelo** por partida (p. ej. hacer creer que irá por un paso) y **una retirada táctica** sin penalización.

### 4.4 Roles avanzados (fases posteriores)
| Rol | Efecto | Contrapeso |
|---|---|---|
| Rastreador (Cazador) | Ve qué pasos han estado "calientes" en etapas anteriores | Menos entrada de bote propia |
| Espía (Cazador) | Obtiene una pista parcial del paso del Transportista | Costo en vigilantes |
| Guardián (Transportista) | Bloquea un paso para los Cazadores una vez | Reduce el valor desbloqueado |

Todo rol debe tener contrapeso económico o de recursos, nunca ser estrictamente mejor.

## 5. Modos de juego

| Modo | Descripción |
|---|---|
| Clásico | Reglas base, 1 Transportista vs 2–6 Cazadores |
| Relámpago | 3 etapas, 10 s por decisión |
| Liga | Partidas puntuadas por temporada con ranking y ELO por rol |
| Equipos | Cazadores coordinados en un equipo con chat; el equipo rival juega de Transportista |
| Torneo | Eliminación; cada ronda alterna de rol |
| Espectador / Show en vivo | Un anfitrión narra mientras el público ve el historial; sin apuestas del público sobre el resultado |

El espectador **no apuesta** sobre el resultado: hacerlo convertiría la plataforma en un libro de apuestas.

## 6. Economía

Principio ya decidido: el valor de la carga sube por **aportes reales de los Cazadores**, nunca por el solo paso del tiempo. El bote `P` es la única fuente de valor; la casa no crea valor.

Esquema propuesto (parámetros a validar en la simulación):

- **Valor desbloqueado** tras la etapa `k`: `V_k = f_k · P`, con `f_k` creciente (p. ej. 10 %, 25 %, 45 %, 70 %, 100 %).
- **Entrega** (etapa 5): el Transportista recibe su fianza `S` más `V_5` (menos comisión).
- **Retirada** tras la etapa `k`: el Transportista recibe `S` más `V_k` (menos comisión); el resto de `P` se devuelve a los Cazadores a prorrata de su entrada.
- **Intercepción** en la etapa `k`: la fianza `S` y el valor ya desbloqueado hasta esa etapa se reparten entre los Cazadores que acertaron; el resto de `P` se devuelve a todos los Cazadores.
- **Comisión de la casa:** porcentaje sobre el premio pagado (no sobre las devoluciones).

Propiedades que debe cumplir el esquema (criterios de aceptación de la simulación):

1. **Suma cero con comisión:** `Σ pagos + comisión = S + P` en todas las partidas. Sin creación de dinero.
2. **Sin estrategia dominante:** ni siempre retirarse ni siempre continuar ni siempre cubrir el mismo paso deben dar ventaja esperada positiva sostenida.
3. **Liquidez:** la mayoría de partidas debe completarse sin esperar más de un umbral definido.
4. **Sin concentración extrema:** la riqueza no debe acumularse en unos pocos jugadores en pocas partidas.
5. **Rol equilibrado:** la tasa de ganancia del Transportista y de los Cazadores debe estar dentro de una banda objetivo (p. ej. 40–60 % de rentabilidad esperada comparable por rol).

## 7. Arquitectura y reutilización

No requiere infraestructura nueva (ver ESTRATEGIA_ANALISIS, sección L). Resumen:

| Necesidad | Pieza existente |
|---|---|
| Ciclo de vida de la partida | `GameSession`, `GameSessionService` |
| Reserva de fianza y entradas | `WalletHold`, `WalletReservationService` |
| Emparejamiento | `MatchmakingService` (ELO) |
| Reputación | `ReputationService` |
| Pagos idempotentes | `GamePrizeService` (clave `cargas_{session}:{rol}:{user}`) |
| Resultado final y XP | `GameCompletionService`, `game_participations` |
| Tiempo real | Laravel Reverb |
| Identificador | `GameSlug::CARGAS` |

**Pieza nueva de dominio:** `GameSessionParticipant` (rol, entrada, estado) y el estado de la partida por etapa. Las decisiones secretas se guardan en servidor (Redis con expiración) y **no se emiten** hasta la revelación; el cliente nunca recibe las decisiones de otros antes de tiempo.

**Concurrencia** (ya analizada en ESTRATEGIA_ANALISIS, sección O):
- Abandono mientras se resuelve la etapa → `lockForUpdate()` sobre hold y sesión.
- Resolución de etapa → transición atómica de estado (`WHERE status = 'RUNNING'`); solo una resolución gana.
- Pagos duplicados → idempotencia con clave determinística.
- Desconexión de un jugador → decisión por defecto "sin vigilancia" o "retirada" según el rol; nunca azar.

## 8. Riesgos y mitigaciones

| Riesgo | Mitigación |
|---|---|
| **Arranque en frío** (no hay jugadores simultáneos) | Cazadores y Transportistas bot **etiquetados como bots** en moneda ficticia; partidas programadas por horario; modo asíncrono posterior |
| **Colusión** (una persona con dos cuentas mueve dinero entre ellas) | Vinculación por dispositivo/IP/wallet, límite de partidas repetidas entre las mismas cuentas, detección de patrones de "transferencia" (Transportista que siempre es interceptado por la misma cuenta), integración con `AntiCheatService` |
| **Resultado reducible a azar** | Elementos de la sección 4; revisar datos reales y reforzar habilidad antes de dinero real |
| **Percepción de juego de azar o apuestas** | Sin probabilidad de captura, sin apuestas de espectadores, revisión legal por país |
| **Desequilibrio de roles** | Simulación (sección 9) y ajuste de `f_k`, fianza y entradas con datos |
| **Complejidad** | MVP mínimo (sección 10), roles avanzados solo después |

> **Aviso legal:** entradas en dinero real con premio dependiente del resultado frente a otros jugadores pueden regularse como concursos de habilidad o apuestas según el país. Requiere revisión legal antes de activar dinero real. Las Fases 1 y 2 usan moneda ficticia.

## 9. Plan de simulación (Fase 9 del plan de estrategia)

Fuera del repositorio de producción (script standalone o hoja de cálculo).

**Variables:** fianza `S`, entrada `E`, número de Cazadores, etapas, curva `f_k`, comisión, vigilantes por etapa, pasos y sus atributos, duración, frecuencia de entrada y retirada.

**Poblaciones simuladas:** estrategias fijas (siempre el mismo paso), aleatorias, adaptativas (lee historial) y mezcladas; 100 a 100.000 partidas por escenario.

**Métricas de salida:**
- Rentabilidad esperada por rol y por estrategia.
- Existencia de estrategias dominantes.
- Tasa de entrega, retirada e intercepción por etapa.
- Distribución de resultados y concentración de riqueza.
- Partidas sin liquidez.
- Conservación del dinero (`Σ pagos + comisión = S + P`).

**Criterio de paso:** se cumplen las cinco propiedades de la sección 6. Si no, se ajustan parámetros y se repite; no se escribe código de producción antes.

## 10. Plan por fases

| Fase | Alcance | Moneda |
|---|---|---|
| 0 | Simulación económica y revisión legal | — |
| 1 | MVP: 1 Transportista + N Cazadores, 5 etapas, retirada, intercepción, entrega; bots para arranque en frío | Ficticia |
| 2 | Historial, pasos con riesgo/valor, recursos limitados, ranking y ELO por rol | Ficticia |
| 3 | Antifraude de colusión probado; piloto cerrado con dinero real donde la ley lo permita | Real (limitada) |
| 4 | Roles avanzados (Rastreador, Espía, Guardián), modos Equipos, Torneo y Show en vivo | Real |

Orden recomendado frente a otros juegos: **Stop primero** (más barato, valida la plataforma); Cargas es el juego diferenciador a medio plazo.

## 11. Decisiones abiertas

1. ¿Intercepción por **pasos con vigilancia** (este diseño) u otra mecánica (mapa, tiempo real)?
2. ¿Número de etapas y pasos por etapa del MVP (5 × 3 propuesto)?
3. ¿Los Cazadores que fallan recuperan parte de su entrada o la pierden?
4. ¿La fianza del Transportista es fija o la elige él?
5. ¿Qué país se usa para el piloto con dinero real, tras la revisión legal?
