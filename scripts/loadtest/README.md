# Pruebas de carga

Antes de anunciar el lanzamiento, medir cuántos jugadores aguanta una sala en
vivo. **Siempre contra un servidor de pruebas** con la misma imagen y recursos
que producción, nunca contra producción.

## Tiempo real (lo más crítico)

`bingo-realtime.js` abre N conexiones WebSocket a Reverb suscritas a una sala
y cuenta las bolas que recibe cada una.

1. Instalar k6: https://grafana.com/docs/k6/latest/set-up/install-k6/
2. Crear en el servidor de pruebas una sala con inicio manual y algunos cartones.
3. Correr la prueba y, ya con las conexiones abiertas, iniciar el sorteo:

```bash
k6 run \
  -e WS_URL=wss://ws.staging.example.com \
  -e APP_KEY=<REVERB_APP_KEY> \
  -e ROOM_ID=<id de la sala> \
  -e VUS=2000 -e DURATION=300 \
  scripts/loadtest/bingo-realtime.js
```

| Métrica | Qué significa | Meta |
|---|---|---|
| `ws_subscribed` | conexiones que lograron suscribirse a la sala | > 99 % |
| `ws_received_balls` | conexiones que recibieron bolas durante el sorteo | > 99 % |
| `ws_connect_ms` p95 | tiempo hasta conectar | < 2 s |
| `ws_errors` | errores del protocolo o del socket | ~0 |

Ir subiendo `VUS` (500 → 1000 → 2000 → 5000) hasta que falle algún umbral:
ese es el techo de una instancia de Reverb. Sin `ext-uv` el techo es ~1.000.

**La máquina que corre k6** también necesita un límite alto de archivos
abiertos (`ulimit -n 65536`) o se queda sin sockets antes que el servidor.

## Qué mirar en el servidor durante la prueba

- `docker stats playrke_reverb`: CPU y memoria de Reverb.
- Logs de `queue-bingo-draw`: que el sorteo no se atrase entre fichas.
- `php artisan bingo:active-draws` y el lobby de la sala: el sorteo termina y
  paga normalmente.


# Trivia: ruta de respuesta

`php artisan trivia:loadtest` mide `POST /trivia-game/game/{id}/answer`: arma una sala con N jugadores, inicia la
partida y hace que todos respondan la primera pregunta repartidos en una ventana, desde varios procesos en paralelo.
Cada petición pasa por el kernel HTTP real (middleware, límites de uso, autorización y controlador) contra
PostgreSQL, MySQL y Redis reales.

**Qué mide y qué no.** Mide la aplicación y la base de datos. **No** mide Nginx, PHP-FPM, la red ni Reverb (el tiempo
real se prueba con k6, arriba). Solo corre con `APP_ENV=testing` (crea y borra usuarios, sala y partida): nunca contra
una base con datos reales. La caché, la cola y la sesión tienen que ser Redis, como en producción; con la caché en
memoria (`array`) cada proceso tiene la suya y los contadores y límites no se comparten, así que la prueba miente.

```bash
APP_ENV=testing CACHE_STORE=redis QUEUE_CONNECTION=redis SESSION_DRIVER=redis \
  php artisan trivia:loadtest --players=1000 --workers=16 --spread=1000
```

Opciones: `--players` (jugadores), `--workers` (procesos), `--spread` (ventana en ms en la que responden), `--keep`
(no borrar los datos). Cada proceso es un `php artisan` nuevo (no un fork: compartiría los sockets de Redis).

Comprueba también la consistencia: toda respuesta aceptada debe quedar guardada una sola vez y la pregunta debe cerrarse
al responder todos. Si no, imprime `INCONSISTENCIA`.

## Resultados (máquina de 4 núcleos compartida con Postgres, MySQL y Redis)

| Jugadores | Procesos | Ventana | Aceptadas | Latencia p50 / p95 / p99 | Resp/s |
|---|---|---|---|---|---|
| 100 | 4 | 2 s | 100 / 100 | 24 / 44 / 115 ms | 50 |
| 500 | 4 | 3 s | 500 / 500 | 28 / 34 / 56 ms | 167 |
| 1000 | 16 | 1 s | 1000 / 1000 | 77 / 108 / 415 ms | 215 |

- Sin errores, sin respuestas perdidas ni duplicadas, y el cierre anticipado de la pregunta funciona con 1000.
- Cada respuesta hace **6 consultas a Postgres y 1 a MySQL** (los roles del jugador): inscripción, «ya respondió»,
  bloqueo de la fila, inserción, puntaje (con bloqueo) e inserción/actualización del puntaje; ~10 ms de base sin
  contención y ~25 ms con 1000 en ráfaga.
- Con 1000 en 1 s el tope fue ~215 resp/s: **la máquina de pruebas se saturó** (16 procesos de carga, Postgres, MySQL y
  Redis en 4 núcleos), no se llegó a un límite medido de la aplicación. En producción el techo depende del hardware.
- Una sala real reparte las respuestas en varios segundos (leer la pregunta, pensar), no en 1 s.

## Qué no se probó
Nginx/PHP-FPM, conexiones nuevas por petición, PgBouncer, el broadcast del cierre a 1000 clientes, ni varias salas a la
vez. La última consulta de Postgres por respuesta en una conexión nueva incluye `SET statement_timeout` (~13 ms en la
primera consulta de cada conexión): con PHP-FPM sin conexiones persistentes se paga en cada petición, por eso conviene
medirlo en el servidor de pruebas real.
