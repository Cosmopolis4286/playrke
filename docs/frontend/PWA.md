# PWA mínima (app instalable)

PlayRKE se puede **instalar en el teléfono** («Añadir a pantalla de inicio») y abre sin barra del navegador. No es una app nativa ni funciona sin conexión: el juego, el saldo y las partidas siempre necesitan red.

## Piezas
| Pieza | Archivo | Qué hace |
|---|---|---|
| Manifest | `backend/public/manifest.webmanifest` | Nombre, colores (`#060324`, el fondo oscuro de la app), `display: standalone`, íconos 192/512 y maskable |
| Íconos | `backend/public/img/pwa/` | Logo sobre fondo oscuro; `apple-touch-icon` para iOS |
| Etiquetas | `backend/resources/views/includes/pwa-head.blade.php` | Enlaza el manifest y define `theme-color`; incluida en `template/head` (plantilla de jugadores y login) y en `layouts/inertia` |
| Service worker | `backend/public/sw.js` | Notificaciones push + caché de **solo estáticos públicos** + página sin conexión |
| Página sin conexión | `backend/public/offline.html` | Se muestra al navegar sin red |
| Registro | `backend/resources/js/utils/pwa.ts` | Lo llaman `inertia.ts` y `app.ts`; solo en producción |
| Nginx | `backend/docker/nginx/app.conf` | `sw.js` y el manifest con `Cache-Control: no-cache` |

## Qué se guarda y qué no
- **Se guarda:** `/build/assets/*` (archivos con hash, cache-first) y `/img/`, `/css/`, `/js/`, `/template/`, `/sounds/` (se sirven de la caché y se refrescan en segundo plano). Tope de 200 entradas.
- **No se guarda nunca:** páginas HTML, respuestas de Inertia o JSON, peticiones que no sean GET, otros orígenes, WebSockets ni `/img/customer*`. Una partida o un saldo viejos serían peores que un aviso de «sin conexión».
- Para invalidar la caché de estáticos: subir `VERSION` en `sw.js` (las versiones anteriores se borran al activarse).

## Cómo se probó
Pruebas de `sw.js` con vitest (`resources/js/utils/sw.test.ts`), de manifest/íconos/etiquetas con PHPUnit (`tests/Feature/Platform/PwaTest.php`) y una comprobación manual en Chromium: el service worker toma el control, guarda los estáticos y, sin red, muestra la página sin conexión.

## Límites
- **Sin probar en un teléfono real** ni en Safari/iOS (el instalador y los avisos push de iOS solo funcionan con la app ya añadida a la pantalla de inicio).
- **Sin botón «Instalar»** propio: se instala desde el menú del navegador (Chrome puede mostrar su aviso).
- La interfaz sigue siendo la de escritorio (AdminLTE) en las pantallas de administración y de Bingo: instalarla no la vuelve cómoda en móvil.
- Los CSS/JS bajo `/css`, `/js` y `/template` no llevan hash: un despliegue nuevo se ve en la segunda carga (se refrescan en segundo plano).
- Requiere HTTPS en producción (o `localhost`).
