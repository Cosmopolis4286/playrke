# Texto libre: HTML, CSV, nombres y límites

## HTML que se muestra con `v-html`
- **Reglamento del Bingo** y **título de la portada** (solo la sección `hero`) se sanitizan **al guardar en el servidor** (`App\Support\HtmlSanitizer`, HTMLPurifier con lista cerrada de etiquetas y esquemas `http/https/mailto/tel`) y **al pintar en el cliente** (`utils/sanitizeHtml.ts`, DOMPurify con la misma lista). El título solo admite formato en línea (`br, span, strong, em…`).
- El filtro anterior (propio) se dejaba evadir con `java&#9;script:`, `xlink:href` en SVG, `<meta refresh>`, `<base>`, estilos que cubren la pantalla y `formaction`. Los casos están cubiertos en `utils/sanitizeHtml.test.ts` y `FreeTextHardeningTest`.
- Otros `v-html` (insignias de estado, términos y privacidad) son contenido interno, no texto de usuarios.

## CSV
Todo export escribe por `App\Support\SafeText::putCsv()` (o el trait `StreamsCsvExport`), que antepone `'` a valores que empiezan por `= + - @` (fórmulas de Excel), salvo los numéricos (`-12.50`, `+58412…`). Un test falla si aparece un `fputcsv(` suelto en `app/`.

## Normalización de texto
`NormalizeFreeText` (grupos `web` y `api`) quita de cuerpo y query los caracteres de control (menos salto de línea y tabulación) y los invisibles o de dirección de texto (U+200B/C, U+2060, U+FEFF, U+00AD, U+200E/F, U+202A–202E, U+2066–2069). Se conserva U+200D para los emojis compuestos. No toca `password*`, `token` ni `secret`. Cuenta las peticiones limpiadas por día (solo el número, sin el valor).

## Nombre de usuario
`App\Rules\SafeUsername`: 3–30 caracteres ASCII (`A–Z a–z 0–9 . _ -`), empezando por letra o número. Se exige en registro, vendedores del manager y al **cambiar** el username en el perfil. Quien ya tiene uno antiguo fuera de formato puede seguir editando el resto de su perfil; Negocio › Texto libre lista cuántos hay y los últimos 20 para decidir una migración manual.

## Correos
Los datos de usuario que van en tablas o texto Markdown de los correos pasan por `SafeText::markdown()` (escapa `[ ] ( ) | * _ …`) para que un `username` no cree enlaces ni rompa la tabla.

## Límites
`config/text.php` reúne las longitudes de referencia (username 30, nombre 100, título 255, descripción 1000, nota/razón/biografía 500, mensaje en vivo 140) y el tope de 500 caracteres por texto dentro de `notifications.data` (aplicado en `NotificationService::create`, con limpieza de invisibles).

## Métricas
Negocio › Texto libre (`GET /admin/text-safety/overview`, `users.view`): usernames fuera de la regla, peticiones normalizadas por día (14 días) y límites en uso.

## Despliegue
Sin migraciones. Dependencias nuevas: `ezyang/htmlpurifier` (Composer) y `dompurify` (pnpm); `jsdom` solo para tests. HTMLPurifier guarda su caché en `storage/framework/cache/htmlpurifier`.
