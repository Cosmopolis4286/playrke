# Eventos de seguridad y consentimientos

Regla del proyecto: **todo dato que se guarda para métricas debe tener su endpoint y su vista.** Mapa de esta parte:

| Dato | Endpoint | Vista |
|---|---|---|
| Accesos y cambios de credenciales (`user_security_events`) en un rango: logins, fallos, IP nueva, IP/cuentas con fallos repetidos, cambios de contraseña y PIN, accesos de administradores | `GET /admin/security/overview?from=&to=` (permiso `users.view`) | Menú Monitoreo → **Seguridad de cuentas** (`/admin/security`) |
| Historial de un usuario (accesos + términos aceptados) | `GET /admin/security/lookup?username=` y `GET /admin/security/users/{user}/events` (`users.view`) | Seguridad de cuentas → «Historial de un usuario» |
| Actividad de la propia cuenta | `GET /profile/security-activity` | Perfil → pestaña **Seguridad** → «Actividad de tu cuenta» |
| Aceptación de términos por versión (`user_consent_events`) | `overview` (bloque `consent`) y los endpoints por usuario | Seguridad de cuentas → «Términos de uso» y el historial del usuario |

## Qué se registra

`SecurityEventRecorder` guarda, siempre en modo «mejor esfuerzo» (un fallo se loguea y nunca interrumpe al usuario):

| Evento | Dónde se dispara |
|---|---|
| `login_success` / `login_failed` / `logout` | `AuthenticatedSessionController`, `LoginRequest` |
| `password_changed` | `ProfileController::changePassword` |
| `password_reset` (por correo) | `NewPasswordController` |
| `password_reset_by_admin` | `AdminUserController::resetPassword` (guarda `admin_id`) |
| `withdrawal_pin_set` / `withdrawal_pin_changed` / `withdrawal_pin_failed` | `WalletService` |
| `impersonation_started` | `ImpersonationService` (guarda `admin_id`) |

- **Nunca** se guardan contraseñas, PIN ni tokens. En un login fallido de un usuario inexistente queda solo el identificador tecleado (truncado a 120) para detectar fuerza bruta; si el usuario existe se enlaza a su `user_id`.
- `is_new_ip`: el acceso exitoso viene de una IP que ese usuario no había usado antes (el primer acceso de todos no cuenta como nuevo).
- `device`: `web`, `mobile` u `other` según el User-Agent.
- Los intentos bloqueados por el limitador de login (429/422 por demasiados intentos) no generan evento: el limitador corta antes de autenticar.
- «Revisar» en el resumen = 5 o más fallos de la misma IP o de la misma cuenta en el rango (`FAILURE_ALERT_THRESHOLD`). Es una señal, no una prueba.

## Consentimientos

`users.tos_accepted_*` solo conserva la **última** versión. `user_consent_events` guarda cada aceptación (versión, IP, navegador, origen) para tener la prueba de qué aceptó cada usuario y cuándo. La migración rellena lo ya aceptado con `source = backfill` (una fila por usuario, la última versión, sin navegador). Hoy se registra el tipo `tos`; el esquema admite otros tipos de consentimiento.

El resumen muestra qué porcentaje de usuarios (no eliminados ni cuentas de sistema) está en la versión vigente de los términos y cuántos hay por versión.
