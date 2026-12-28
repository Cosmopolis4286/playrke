# Búsqueda y filtros de listados

## Cómo busca
- `App\Support\Search\SearchTerm` limpia el texto (sin invisibles, 2–100 caracteres, espacios colapsados), **escapa `%`, `_` y `\`** y arma el patrón. Un arreglo como término se ignora. Todos los `LIKE` de `app/` pasan por `SearchTerm::contains()/prefix()` (un test falla si aparece uno sin escapar).
- Las búsquedas de administración (usuarios, jugadores, comercios, movimientos de billetera, salas de Bingo, KYC, administradores, jugadores externos…) van **por prefijo de palabra** sobre columnas con índice: cada palabra del término debe empezar por `username`, `email`, `first_name`, `last_name` o `phone_number` (`wherePrefixWords`). «juan perez» encuentra a Juan Perez; «jp1@» encuentra por correo.
- Medido con 200 000 usuarios y 150 000 movimientos (consulta de conteo, local):

| Búsqueda | Antes («contiene») | Ahora (prefijo) |
|---|---|---|
| Lista de usuarios, sin coincidencias | 207 ms | 4 ms |
| Lista de usuarios, 1 111 coincidencias | 100 ms | 4 ms |
| Movimientos, por nombre/correo | 139 ms | 27 ms |
| Movimientos, por número | 193 ms | 33 ms |
| Movimientos, por referencia | 143 ms | 31 ms |

- **Movimientos de billetera:** la referencia se busca por prefijo; el ID, por los **últimos 8 dígitos** (columna calculada indexada `id_suffix = id % 10^8`) o el ID completo (15+ dígitos). Con menos de 8 dígitos no se busca el ID.
- **Consecuencia del prefijo:** «erez» ya no encuentra «Perez», ni un apellido compuesto por su segunda parte («Gonzalez Perez» por «perez»). Si el soporte lo echa en falta, `SEARCH_CONTAINS=true` devuelve el modo «contiene» en nombres y referencias (más lento: ~200 ms con 200 000 usuarios).

## Protección de listados (`LimitListQueries`)
Middleware en `web` y `api` sobre peticiones GET:
- Descarta como filtro un **arreglo** (`?status[a]=b` provocaba un `TypeError` y un 500) en `search, q, term, status, type, sort, direction, per_page, page, date_from, date_to`.
- **Topa `per_page` a 100** (`search.max_per_page`; antes pagos, escrow, movimientos de plataforma y reportes de Bingo aceptaban cualquier valor). Los valores inválidos (0, texto) los rechaza la validación de cada endpoint.
- Acota y limpia el texto de búsqueda.
- **Limita la frecuencia**: 120 búsquedas/listados por minuto y persona (`SEARCH_PER_MINUTE`); responde 429 con `Retry-After`.

## Selector global y de usuarios
`/users/search` y la búsqueda global muestran **solo `username`** a quien no es admin/superadmin, y para ellos buscan solo por `username` (antes se podía enumerar nombres reales y comprobar correos). Administración sigue viendo `username (nombre apellido)` y busca también por correo y nombre.

## Índices (migración `2027_01_18_000001`)
`users.phone_number`, `commerces.name` y `wallet_movements.id_suffix` (virtual). En tablas grandes crear los índices fuera de hora punta. `users.first_name/last_name`, `wallet_movements.reference_id` y `users.username/email` ya tenían índice.

## Vigilancia
Negocio › Búsquedas (`GET /admin/search/overview`, `users.view`): por día, búsquedas lentas (consulta con `LIKE` ≥ `SEARCH_SLOW_MS`=300 ms), bloqueadas por frecuencia, páginas topadas y filtros descartados. El detalle de una consulta lenta (SQL sin valores y origen) lo registra `QueryMonitor` si `ops.slow_query_ms` está activo.

## Guía para pantallas con búsqueda
- Esperar ≥ 300 ms tras la última tecla (debounce) y no buscar con menos de 2 caracteres.
- Volver a la página 1 al cambiar el texto o un filtro.
- Mostrar el modo de búsqueda («empieza por») en el placeholder cuando el listado sea de administración.
- Un 429 debe mostrarse como «demasiadas búsquedas, espera unos segundos», no como error genérico.

## Despliegue
Migración `2027_01_18_000001`. Variables opcionales: `SEARCH_CONTAINS`, `SEARCH_PER_MINUTE`, `SEARCH_SLOW_MS`.
