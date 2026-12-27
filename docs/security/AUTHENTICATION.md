# Autenticación y autorización

## Modelo efectivo

La autenticación interactiva principal usa el guard `web` de Laravel con driver `session`. No es un login JWT ni una API Bearer. Sanctum está instalado para SPA stateful, pero el flujo principal conserva la cookie de sesión.

Archivos de referencia:
- `backend/routes/auth.php`
- `backend/app/Http/Controllers/Auth/AuthenticatedSessionController.php`
- `backend/app/Http/Requests/Auth/LoginRequest.php`
- `backend/config/auth.php` y `backend/config/sanctum.php`
- `backend/routes/channels.php`

## Login y logout

1. El cliente envía credenciales por POST a `/login`.
2. `LoginRequest::authenticate()` valida credenciales y aplica limitación de intentos.
3. Laravel regenera el identificador de sesión tras autenticar.
4. Se cargan roles y se guarda el rol principal en sesión.
5. La cookie de sesión permite solicitudes posteriores.
6. `POST /logout` cierra el guard, invalida la sesión y regenera el token CSRF.

## Cookies y CSRF

Configura `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE`, `SESSION_SAME_SITE`, `SANCTUM_STATEFUL_DOMAINS` y CORS con orígenes explícitos. En producción exige HTTPS y cookies seguras. No uses comodines de origen con credenciales.

## Autorización

El proyecto combina roles/permisos Spatie, middleware y Policies. Las rutas administrativas requieren autorización específica; las operaciones financieras validan propiedad y estado dentro de la transacción. La UI no es un límite de seguridad: cada endpoint valida en servidor.

## WebSockets

Las reglas están en `backend/routes/channels.php`. Los canales privados verifican identidad, pertenencia y permisos; los canales públicos solo transportan información destinada a todos.

## Mantenimiento

- Mantener throttling en login, registro, reset y verificación.
- Añadir tests de acceso denegado para roles y recursos ajenos (IDOR).
- Revisar CORS, dominios stateful y flags de cookie al cambiar dominios o despliegue.
- No introducir tokens persistentes sin expiración, revocación y almacenamiento seguro.


## Endurecimiento de acceso y panel (auditoría)

- **Contraseñas**: una sola política (`Password::defaults()` en `AppServiceProvider`): mínimo `AUTH_PASSWORD_MIN_LENGTH` (8) con letras y números, en registro, restablecimiento, cambio desde el perfil y `PUT /password`.
- **Sesiones**: cambiar la contraseña cierra las demás sesiones (la actual sigue); restablecerla por correo o que un administrador la restablezca cierra todas (`SessionRevoker`). Activar 2FA también cierra las demás. `sessions:prune` (cada hora) borra en lotes las caducadas; la lotería de Laravel queda apagada con el driver `database`.
- **Fuerza bruta**: además del límite por usuario+IP (5 fallos), hay un contador por **cuenta** sin IP (`AUTH_ACCOUNT_MAX_FAILURES`, 20 en `AUTH_ACCOUNT_WINDOW_SECONDS`, 15 min) que frena a quien rota IPs; se limpia con un login correcto. Umbral alto para que un tercero no bloquee fácilmente a la víctima.
- **2FA (TOTP, RFC 6238)**: se activa en Perfil → Seguridad (contraseña + QR + primer código) y entrega 8 códigos de recuperación de un solo uso. En el login, con credenciales correctas la respuesta es `{two_factor_required: true}` y la sesión solo se abre tras `POST /two-factor-challenge` (código o recuperación; 5 fallos / 5 min por usuario; un TOTP no se acepta dos veces). Desactivarla o regenerar códigos pide contraseña + código. El secreto y los códigos se guardan cifrados y nunca salen en JSON ni en `audits`.
- **2FA obligatorio por rol**: `AUTH_TWO_FACTOR_REQUIRED_PREFIXES=superadmin,admin,treasurer` (vacío = opcional). Quien aún no la activó solo puede abrir su perfil y cerrar sesión (JSON → 403 `two_factor_setup_required`).
- **Si se pierde el móvil**: otro administrador usa `PUT admin/user/{id}/reset-two-factor`, o desde el servidor `php artisan auth:reset-two-factor <email|username>`. Ambos desactivan 2FA, cierran sesiones y dejan evento de seguridad.
- **Rendimiento del panel**: la versión de TOS vigente se cachea completa (antes 1 consulta por petición); el autocompletar de usuarios (`/users/search`) busca por prefijo en username, email, nombre y apellido, con índices (645 → 0,4 ms con 300 000 usuarios); el historial de suplantaciones resuelve los cierres en una consulta (antes 20 por página).
- **Sesiones activas (dashboard superadmin)**: con Redis no hay tabla `sessions`; `TrackUserSession` da un latido por sesión como máximo cada minuto a un conjunto ordenado de Redis y `ActiveSessionsCounter` cuenta las de los últimos 15 min. Con driver `database` sigue contando la tabla.
