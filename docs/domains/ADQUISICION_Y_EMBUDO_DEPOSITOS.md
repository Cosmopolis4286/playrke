# Adquisición y embudo de depósitos

Regla del proyecto: todo dato guardado para métricas tiene su endpoint y su vista.

| Dato | Endpoint | Vista |
|---|---|---|
| Origen del registro (`users.signup_source/medium/campaign/referrer/device`) por canal, campaña, dispositivo y país, con verificados, depositantes, depósitos y conversión | `GET /admin/acquisition/overview?from=&to=` (permiso `payments.manage`) | Monitoreo → **Adquisición** (`/admin/acquisition`) |
| Gasto de marketing (`acquisition_costs`) y costo por registro / por depositante | `GET/POST /admin/acquisition/costs`, `DELETE /admin/acquisition/costs/{id}` | Adquisición → «Gasto de marketing» |
| Primer depósito acreditado (`users.first_deposit_at`), órdenes de depósito USDT (`usdt_deposit_orders`) y de compra de productos (`payment_orders`): creadas, detectadas, acreditadas, expiradas, fallidas | `GET /admin/deposits/funnel?from=&to=` | Monitoreo → **Embudo de depósitos** (`/admin/deposits/funnel-page`) |

## Cómo se captura

- La página de registro guarda en `sessionStorage` (primer contacto) `utm_source`, `utm_medium`, `utm_campaign` y **solo el dominio** del referrer (nunca ruta ni parámetros) y lo envía como `attribution` al registrarse. Es opcional y nunca bloquea el registro.
- `SignupAttributionService` normaliza los valores (minúsculas, `[a-z0-9._-]`). Sin `utm_source`: `referral` si llegó con código de referido, el dominio del referrer si lo hay, o `direct`. Usuarios anteriores a esta función quedan como «sin-dato».
- `first_deposit_at` se marca la primera vez que se acredita un depósito USDT a la billetera o se entrega una compra de producto. La migración la rellena con lo histórico.
- El campo «Canal» del gasto debe coincidir con el `utm_source` para que el costo por registro/depositante cuadre.

## Cómo leerlo

- La adquisición es por **cohorte**: usuarios registrados dentro del rango y sus depósitos acreditados hasta hoy.
- Costo por registro/depositante = gasto del rango en ese canal ÷ registros/depositantes del rango. Si no hay gasto cargado, aparece «—».
- Cuentas de sistema y usuarios eliminados no cuentan.
