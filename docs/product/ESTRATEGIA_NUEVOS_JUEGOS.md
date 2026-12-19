# Estrategia de nuevos juegos y plataforma

> Documento de producto: conserva contexto y recomendaciones, no es un runbook ni el estado actual del código.

## Principio

Un juego se copia en meses. Lo que no se copia es la infraestructura: red de agentes que mueven efectivo, billetera, tiempo real y comercios que venden. Los juegos son la puerta de entrada; el negocio es la plataforma.

## Comparativa: Bingo, Trivia y Stop

| | Bingo | Trivia | Stop |
|---|---|---|---|
| Empuje (viralidad y hábito) | Alto, público más tradicional | Medio-alto | Muy alto |
| Carácter disruptivo | Bajo | Medio | Alto |
| Habilidad vs. azar | Mucho azar | Habilidad | Habilidad y creatividad |
| Modos de juego | Pocos | Varios, repetitivos | Muchos |
| Costo de contenido | Bajo | Alto (preguntas continuas) | Casi nulo (lo crean los jugadores) |
| Riesgo regulatorio | El más alto | Bajo | Bajo |
| Costo de construcción | Ya hecho | Ya existe el dominio | Medio-bajo reutilizando Trivia |

**Recomendación:** Stop como producto estrella; Bingo sigue como motor de ingresos actual; Trivia como formato de eventos patrocinados dentro de la misma plataforma. Diseño de Stop en [STOP.md](../domains/STOP.md).

## Ideas de plataforma (por impacto)

1. **Game shows en vivo con anfitrión:** presentadores o influencers conducen trivias, Stop o bingos; monetización con regalos virtuales, entradas y patrocinio. El anfitrión trae su audiencia.
2. **Plataforma para organizadores (SaaS):** iglesias, colegios, clubes, ONG y empresas montan sus propios eventos; suscripción o comisión por evento.
3. **Fintech con los juegos como adquisición:** la red de efectivo (recargas, pago de servicios, envíos, retiros por agente) genera comisiones recurrentes independientes de cualquier juego.
4. **Torneos de conocimiento con patrocinador:** la marca pone el premio y la audiencia.
5. **Preparación de exámenes con ligas:** suscripción de padres y patrocinio educativo.
6. **Juegos dentro de WhatsApp:** retos y rankings compartibles.

## Fintech como gancho (detalle)

Ya existen piezas de una red de puntos de cobro: vendedores y agencias que reciben efectivo y aprueban pagos, libro de remesas agencia → comercio, cierre de caja diario, reversa de pagos y jugadores externos solo con teléfono.

Modelo: el jugador llega por un juego, deja saldo vía un agente y lo usa en servicios que no son juegos (recargas, pago de servicios, envíos, gift cards). El agente cobra comisión por operación, lo que lo motiva a traer usuarios.

Requisitos: integración con agregadores de recargas, ledger de comisiones por agente y comercio, conciliación diaria, KYC y límites por nivel.

**Riesgo principal:** custodiar y mover dinero de terceros suele requerir licencia de dinero electrónico o agente de pagos por país, o un socio licenciado. También hay costos de fraude y liquidez (el agente adelanta efectivo).

**Primer paso sugerido:** un solo país, un agregador, solo recargas de celular para las agencias actuales; medir cuántos usuarios recargan sin jugar.

## Otros formatos evaluados

| Formato | Valoración |
|---|---|
| Deducción social tipo Among Us | Versión chat + votación: costo bajo, probar en un trimestre. Versión con mapa 2D: solo si la primera retiene |
| Arenas 2D tipo .io | Viral, costo medio, difícil con dinero real |
| Mundo abierto con economía tipo EVE | Muy alto costo y riesgo; si se hace, versión asíncrona de gestión con moneda interna no convertible |
| 3D | No recomendado: mayor costo sin ingresos adicionales |
| Duelo de quiz 1v1, Pictionary, dominó/ajedrez rápido, auto-battlers | Opciones de bajo-medio costo para fases posteriores |

## Riesgos transversales

- **Dinero real dentro de una economía de juego:** mayor riesgo legal y de fraude; mantener separadas la economía interna y la billetera o validar el encuadre legal por país.
- **Anti-trampas:** con premios aparecen bots y colusión.
- **Foco:** lanzar varios juegos a medias es peor que uno bien hecho.
- **Regulación de premios y regalos virtuales** según país.

## Piloto propuesto

4 semanas, 3 anfitriones, una trivia en vivo reutilizando salas, regalos virtuales como única monetización; medir si el público paga por interactuar antes de construir más.
