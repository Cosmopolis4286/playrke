# Referidos

## Flujo
`/referrals/r/{code}` guarda la cookie `referral` (15 días, primer toque) **sin consultar la base**, así el enlace no revela qué códigos existen (60/min por IP). `POST /register` valida el código: lo vincula solo si existe y el referente está activo. Cuando el referido **verifica su correo** (evento `Verified`) `ReferralAwardService::awardForVerifiedUser` crea el premio (500 XP, `referral_signup`).

## Reglas del premio (`referral_xp_awards`)
- **Uno por referido** (índice único `uniq_referral_award_referred`) y comprobación previa: reenviar el evento no premia dos veces.
- **Tope diario**: 10 premios por referente y día (cuenta premios, con el referente bloqueado: sin carreras). XP y fila del premio en una sola transacción.
- **Misma IP de registro que el referente** → el premio queda `pending_review` **sin XP**. Un admin lo aprueba (entrega el XP) o rechaza.
- **Reversión**: un premio dado se puede revertir (resta el XP, puede bajar de nivel, nunca por debajo de 0 / nivel 1) con motivo obligatorio y evento de seguridad `referral_award_revoked` en el referente.
- FK `ON DELETE SET NULL`: la auditoría sobrevive al borrado físico de un usuario.

## Admin (Growth › Referidos)
- `GET admin/referrals/overview` (`users.view`, caché `REFERRALS_OVERVIEW_CACHE_SECONDS`=120 s; la cola de revisión no se cachea): conversión, tiempos medios hasta verificar y hasta el primer depósito, serie por día, top de referentes (con marca «Revisar»).
- `GET admin/referrals/awards?status=pending_review|granted|rejected|revoked|all&page=` (`users.view`).
- `POST admin/referrals/awards/{id}/approve|reject|revoke` (`users.manage`, 30/min).

## Jugador (perfil › Referidos)
`GET /profile/referrals?page=&per_page=` → resumen (total, verificados, premiados, en revisión, XP) y lista paginada con **solo `username`**, estado (`registered`, `verified`, `rewarded`, `under_review`, `rejected`, `revoked`) y XP ganado.

## Rendimiento (200 000 usuarios)
Métricas de conversión: 780–930 ms con `COUNT(DISTINCT)` y dos JOIN → agregación condicional (premios 1:1 con el referido) y caché de 2 min.
