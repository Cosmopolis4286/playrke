# Visibilidad del sidebar por rol

Sistema que reemplaza el array hardcodeado `exclude_roles` de
`SidebarMenuService::$menuStructure` por una fuente de verdad editable en
base de datos, administrable desde `/sidebar-menu` (solo superadmin).

## Motivación

Antes, ocultar o mostrar un item/submenú del sidebar para un rol específico
requería editar `$menuStructure` en código y desplegar. La estructura del
árbol (título, ícono, ruta, permiso Spatie requerido) sigue viviendo en PHP
— eso no cambió — pero la decisión de **qué rol ve qué item** ahora es un
dato en BD, editable desde una matriz visual en tiempo real.

## Arquitectura

```
$menuStructure (PHP, fuente de verdad de title/icon/route/permission)
        │
        ├── SidebarMenuService::getFlatMenuItemsForMatrix()
        │       └── aplana el árbol a [{key, parent_key, title, permission}]
        │           para alimentar la matriz de administración
        │
        └── SidebarMenuService::isVisibleForRoles(itemKey, userRoles)
                └── consulta sidebar_menu_visibilities (BD)
                    "lista de excepciones" — sin fila = visible por defecto
```

- **Tabla `sidebar_menu_visibilities`**: `item_key` (string, `"padre"` o
  `"padre.hijo"`), `role_id` (FK a `roles`), `is_visible` (boolean, default
  `true`). Único índice compuesto `(item_key, role_id)`.
- **Modelo**: `App\Models\SidebarMenuVisibility`.
- **Resolución de rol**: se indexa por `Role::name` (normalizado a
  minúsculas por el mutator del modelo), **no** por `Role::prefix` — este
  último vive en BD en mayúsculas (`SUPERADMIN`) y no es el campo que
  `$user->getRoleNames()` devuelve ni el que `exclude_roles` comparaba.
- **Superadmin no está blindado**: a diferencia de la Matriz de Permisos
  (donde superadmin siempre aparece marcado y no editable), aquí el
  checkbox de superadmin es editable igual que cualquier otro rol — replica
  el comportamiento que ya existía con `exclude_roles` (ej. "Mis Partidas"
  ya excluía a superadmin antes de esta feature).
- **`permission` (Spatie) no se toca**: sigue siendo el gate real de
  autorización de ruta. Esta tabla solo decide si el link *aparece* en el
  sidebar — no habilita ni deshabilita acceso real a la ruta.

## Componentes

| Capa | Archivo |
|---|---|
| Migración | `database/migrations/2026_07_22_02_create_sidebar_menu_visibilities_table.php` |
| Modelo | `app/Models/SidebarMenuVisibility.php` |
| Seeder | `database/seeders/SidebarMenuVisibilitySeeder.php` |
| Service (menú) | `app/Services/Menu/SidebarMenuService.php` — `isVisibleForRoles()`, `getFlatMenuItemsForMatrix()` |
| Service (admin) | `app/Services/Roles/Admin/SidebarMenuVisibilityService.php` |
| Controller | `app/Http/Controllers/Roles/SidebarMenuVisibilityController.php` |
| Policy | `app/Policies/Roles/Admin/SidebarMenuVisibilityPolicy.php` (requiere `superadmin`) |
| Rutas | `routes/modules/admin.php`, prefijo `sidebar-menu` |
| Tipos TS | `resources/js/types/roles/admin/sidebar-menu.ts` |
| Composable | `resources/js/composables/roles/admin/sidebarMenu/useSidebarMenuVisibility.ts` |
| Matriz (UI) | `resources/js/Components/Roles/Admin/SidebarMenuVisibilityMatrix.vue` |
| Página | `resources/js/Pages/Roles/Admin/SidebarMenu/Index.vue` |
| Helper compartido | `resources/js/utils/roles/roleDisplay.ts` (orden/formato de roles, compartido con `PermissionMatrix.vue`) |

Patrón de UI: matriz item×rol con cambios pendientes (`pendingChanges`)
batcheados y guardado explícito — mismo patrón ya usado por
`PermissionMatrix.vue` + `usePermissions.ts` para la matriz rol×permiso.

## Semántica de "lista de excepciones"

Igual que `modules.is_active`: **ausencia de fila para `(item_key, role_id)`
= visible por defecto**. Un item nuevo agregado a `$menuStructure` no
requiere ninguna migración de datos para ser visible a todos los roles.
Solo se siembran/crean filas para las combinaciones donde el item debe
ocultarse a un rol específico.

## Cómo agregar un item nuevo al sidebar

1. Agregar el item/submenú en `SidebarMenuService::$menuStructure` como
   siempre (title, icon, route, permission).
2. No hace falta tocar `sidebar_menu_visibilities` — el item es visible
   para todos los roles con el `permission` correspondiente hasta que un
   superadmin lo restrinja manualmente desde `/sidebar-menu`.

## Verificación

```bash
# Confirmar que las 3 rutas están registradas
php artisan route:list --path=sidebar-menu

# Probar el pipeline completo vía Tinker (sin depender del navegador)
php artisan tinker --execute="
\$role = App\Models\Role::where('name', 'player')->first();
App\Models\SidebarMenuVisibility::updateOrCreate(
    ['item_key' => 'dashboard', 'role_id' => \$role->id],
    ['is_visible' => false]
);
\$user = App\Models\User::whereHas('roles', fn(\$q) => \$q->where('name', 'player'))->first();
auth()->login(\$user);
\$menu = app(App\Services\Menu\SidebarMenuService::class)->generateMenu();
echo \$menu->has('dashboard') ? 'VISIBLE (fallo)' : 'OCULTO (ok)';
"
```

## Estructura del sidebar: grupos y menús (reorganización)

- **Grupos dentro de cada submenú.** Cada subitem puede llevar `'group' => 'Nombre'`; el sidebar pinta un encabezado entre grupos. Los submenús grandes están ordenados por tarea:
  - **Bingo:** Jugar · Venta · Caja y pagos · Administración · Reportes.
  - **Trivia:** Jugar · Administración · Análisis.
  - **Stop:** Jugar · Administración.
  - **Mi Cuenta:** General · Mi rol.
  - **Negocio:** Mi red · Operación · Finanzas.
  - **Billetera:** Mi dinero · Revisión · Configuración.
  - **Marketplace:** Comprar y vender · Administración.
  - **Usuarios:** Gestión · Por tipo de usuario · Accesos.
  - **Sistema:** Operación · Personalización · Usuarios y seguridad · Negocio · Infraestructura.
- **Reglas de los grupos** (las vigila `SidebarMenuStructureTest`): dentro de un submenú, o todos los ítems llevan grupo o ninguno; cada grupo es un tramo contiguo; el encabezado solo se muestra si el usuario ve más de un grupo en ese submenú; el filtro del sidebar muestra el grupo completo al buscar su nombre.
- **Las claves no se mueven.** Favoritos y visibilidad por rol guardan `padre.hijo`: los ítems existentes conservan su clave y su padre (solo cambió su orden natural y su grupo). La prueba `item_keys_that_users_may_have_as_favorites…` lista las claves que no pueden desaparecer.
- **Menú nuevo «Informes»** (`reports`): vistas de análisis de superadmin que antes solo se alcanzaban desde el tablero o por URL (resumen económico, billeteras y movimientos de la plataforma, conciliación, tasas, RKE, jerarquía comercial, ranking de vendedores, actividad de jugadores, resumen de Trivia).
- **Ítems nuevos en menús existentes:** Bingo (salas automáticas, patrones, configuración) · Stop (métricas) · Mi Cuenta (perfil y seguridad, notificaciones, oportunidades) · Negocio (tasas de la red) · Billetera (órdenes de pago) · Marketplace (mis órdenes) · Usuarios (administradores, jugadores, vendedores, comercios, clientes, tesoreros, historial de suplantaciones) · Sistema (monedas, secciones de la portada, salud del sistema, jobs fallidos).
- **Permisos de los ítems nuevos:** cada uno exige el permiso que ya protege su ruta; las rutas solo de superadmin exigen `superadmin.access` (la prueba comprueba que ninguna ruta `role:superadmin` quede sin esa exigencia). Para dar o quitar un ítem a un rol sigue sirviendo la matriz de «Menú del Sidebar».

## Reorganización por secciones (ítems movidos entre menús)

- **Secciones en la raíz.** Cada menú raíz lleva `'section'` y el sidebar pinta un encabezado al cambiar de sección (solo si el usuario ve más de una; el filtro los oculta mientras se busca):
  - **Juegos:** Bingo · Trivia · Stop
  - **Dinero:** Caja y pagos · Billetera · Marketplace
  - **Cuenta y negocio:** Mi Cuenta · Negocio
  - **Administración:** Informes · Usuarios · Sistema
- **Menú nuevo «Caja y pagos»** (`cash`): las colas de revisión de dinero que estaban repartidas.
  - Revisión: pagos de cartones, USDT, órdenes de pago.
  - Cierre y remesas: cierre de caja, remesas.
  - Su badge de padre suma los pendientes de las colas visibles.
- **«Informes» pasa a ser el centro de análisis:** recibe de Sistema retención, referidos, adquisición, embudo de depósitos, pasivo de billeteras, SLA de revisiones, notificaciones y marketplace/anti-trampa, y de Bingo «Jugadores y ventas perdidas». «Sistema» queda para operación, personalización, usuarios y seguridad e infraestructura.
- **Qué se movió** (la clave `padre.hijo` cambia solo en el padre):
  - `games_bingo.{card_payments_review, cash_closings, agency_remittances}` → `cash.*`
  - `wallet.{usdt_deposit_review, payment_orders}` → `cash.*`
  - `games_bingo.bingo_player_metrics` → `reports.bingo_player_metrics`
  - `system.{retention, referral_conversion, acquisition, deposit_funnel, wallet_liability, review_sla, notification_stats, outcomes}` → `reports.*`
- **Migración de datos** (`2026_12_30_100000_move_sidebar_items_to_cash_and_reports_menus`): renombra esas claves en `sidebar_menu_visibilities` (visibilidad y orden por rol) y en `user_sidebar_favorites`, para que ni las exclusiones por rol ni los favoritos se pierdan. Si ya existe una fila con la clave nueva para el mismo rol/usuario, gana la nueva. Es reversible (`down()`).
- **Regla para el futuro:** mover un ítem a otro padre cambia su clave. Cualquier movimiento futuro debe llevar una migración igual a esta; `SidebarMenuStructureTest` y `SidebarKeyMigrationTest` fallan si una clave desaparece o si el renombrado no coincide con la estructura.
