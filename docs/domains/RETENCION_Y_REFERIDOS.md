# Retención y conversión de referidos

Regla del proyecto: todo dato guardado para métricas tiene su endpoint y su vista.

| Dato | Endpoint | Vista |
|---|---|---|
| Días de actividad por usuario (`user_activity_days`): login, compra, depósito, retiro o juego; DAU/WAU/MAU y retención D1/D7/D30 por cohorte semanal de registro | `GET /admin/retention?from=&to=` (permiso `users.view`) | Monitoreo → **Retención** (`/admin/retention-page`) |
| Referidos (`users.referred_by_user_id`, `referral_xp_awards`, `first_deposit_at`): verificados, depositantes, XP otorgado/revocado, misma IP que el referente | `GET /admin/referrals/overview?from=&to=` (`users.view`) | Monitoreo → **Referidos** (`/admin/referrals-page`) |

## Cómo se llena la actividad

- Cada login correcto marca el día (`SecurityEventRecorder`). Solo hay logins desde que existe el registro de seguridad.
- `metrics:snapshot-user-activity` (diario 00:20 UTC, idempotente, `--date=`) agrega los usuarios con movimientos propios (compra, entrada a trivia, depósito, retiro, compra en marketplace, cripto) del día anterior. La migración rellenó el histórico con la misma regla.
- No cuentan comisiones, premios ni movimientos del sistema.

## Cómo leer la retención

- Cohorte = semana de registro (cuentas de sistema y eliminadas excluidas). D_N = el usuario estuvo activo **exactamente** el día N tras registrarse.
- Solo cuentan los usuarios que ya cumplieron el día N (`eligible`); una cohorte reciente muestra «—» en D30.
- DAU = activos desde ayer; WAU/MAU = últimos 7/30 días; DAU/MAU mide qué tan habitual es el uso.

## Referidos

- Cohorte = referidos registrados en el rango. «Misma IP» compara `registration_ip` del referido con la del referente; «Revisar» aparece si hay alguna o XP revocado. Es una señal para investigar, no una prueba.
