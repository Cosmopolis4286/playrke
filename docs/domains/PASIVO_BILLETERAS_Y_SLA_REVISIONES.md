# Pasivo de billeteras y SLA de revisiones

Regla del proyecto: todo dato guardado para métricas tiene su endpoint y su vista.

| Dato | Endpoint | Vista |
|---|---|---|
| Foto diaria de saldos por moneda (`wallet_daily_snapshots`: saldo, bono, deuda pendiente, retenido en holds, billeteras con saldo), generada por `wallet:snapshot-balances` a las 00:05 UTC | `GET /admin/wallets/liability?from=&to=` (permiso `wallet.movements.manage`) | Monitoreo → **Pasivo de billeteras** (`/admin/wallets/liability-page`) |
| Tiempo de resolución de KYC, depósitos y retiros con aprobación manual (de `created_at` a `reviewed_at` / `processed_at`) y pendientes más antiguos | `GET /admin/review-sla?from=&to=` (`kyc.view` o `wallet.movements.manage`) | Monitoreo → **SLA de revisiones** (`/admin/review-sla-page`) |
| Motivo de rechazo KYC (`kyc_documents.rejection_code`) y de movimientos de billetera (`wallet_movements.rejection_code`) | mismo `GET /admin/review-sla` (`kyc.rejection_codes`); se escribe con `reason_code` en `POST /admin/kyc/{document}/reject` | SLA de revisiones → «Motivos de rechazo»; selector en el diálogo de rechazo de Verificación KYC |

## Notas

- La foto diaria es idempotente por día y moneda (`php artisan wallet:snapshot-balances --date=YYYY-MM-DD`). No se puede reconstruir el pasado: la serie empieza el primer día que corre.
- El objetivo de SLA es `config('review.sla_hours')` (`REVIEW_SLA_HOURS`, 24 por defecto). Mediana y p90 se calculan sobre los documentos o movimientos resueltos en el rango.
- Para depósitos y retiros solo cuentan los resueltos por un administrador (`processed_by` no nulo); los automáticos no distorsionan el SLA.
- Rechazos KYC anteriores a esta función aparecen como «Sin código (anterior)». Un `reason_code` ausente se guarda como `other`.
- Rechazos de movimientos de billetera (depósitos/retiros): `wallet_movements.rejection_code` (pago no recibido, monto distinto, comprobante ilegible/duplicado, datos bancarios, titular, KYC pendiente, información incompleta, otro). Se escribe con `reason_code` en `POST /wallet-movements/{movement}/reject` y `/wallet-movements/bulk/reject`; el diálogo individual lo deduce del motivo rápido elegido (`other` si se reescribe el texto) y el rechazo en lote tiene un selector. El desglose se ve en SLA de revisiones → cada tarjeta de depósitos/retiros. Rechazos anteriores aparecen como «Sin código (anterior)».
