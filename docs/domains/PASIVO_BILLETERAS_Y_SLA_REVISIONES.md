# Pasivo de billeteras y SLA de revisiones

Regla del proyecto: todo dato guardado para métricas tiene su endpoint y su vista.

| Dato | Endpoint | Vista |
|---|---|---|
| Foto diaria de saldos por moneda (`wallet_daily_snapshots`: saldo, bono, deuda pendiente, retenido en holds, billeteras con saldo), generada por `wallet:snapshot-balances` a las 00:05 UTC | `GET /admin/wallets/liability?from=&to=` (permiso `wallet.movements.manage`) | Monitoreo → **Pasivo de billeteras** (`/admin/wallets/liability-page`) |
| Tiempo de resolución de KYC, depósitos y retiros con aprobación manual (de `created_at` a `reviewed_at` / `processed_at`) y pendientes más antiguos | `GET /admin/review-sla?from=&to=` (`kyc.view` o `wallet.movements.manage`) | Monitoreo → **SLA de revisiones** (`/admin/review-sla-page`) |
| Motivo de rechazo KYC (`kyc_documents.rejection_code`: borroso, vencido, no coincide, incompleto, sospecha de fraude, otro) | mismo `GET /admin/review-sla` (`kyc.rejection_codes`); se escribe con `reason_code` en `POST /admin/kyc/{document}/reject` | SLA de revisiones → «Motivos de rechazo»; selector en el diálogo de rechazo de Verificación KYC |

## Notas

- La foto diaria es idempotente por día y moneda (`php artisan wallet:snapshot-balances --date=YYYY-MM-DD`). No se puede reconstruir el pasado: la serie empieza el primer día que corre.
- El objetivo de SLA es `config('review.sla_hours')` (`REVIEW_SLA_HOURS`, 24 por defecto). Mediana y p90 se calculan sobre los documentos o movimientos resueltos en el rango.
- Para depósitos y retiros solo cuentan los resueltos por un administrador (`processed_by` no nulo); los automáticos no distorsionan el SLA.
- Rechazos KYC anteriores a esta función aparecen como «Sin código (anterior)». Un `reason_code` ausente se guarda como `other`.
- **Pendiente:** los rechazos de movimientos de billetera (depósitos/retiros) aún no guardan un código de motivo; hoy solo tienen el mensaje libre al jugador.
