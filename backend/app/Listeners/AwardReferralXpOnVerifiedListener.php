<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Referrals\ReferralAwardService;
use Illuminate\Auth\Events\Verified;

/**
 * Otorga el XP de referido al referente SOLO cuando el referido verifica su
 * email — antes se otorgaba de inmediato en RegisteredUserController::store(),
 * sin esperar verificación. Eso permitía "sybil farming": automatizar la
 * creación de muchas cuentas con el propio código de referido (Turnstile +
 * throttle:5,1 por IP son evadibles con proxies rotativos) para acumular XP
 * ilimitado sin que ninguna de las cuentas falsas necesitara ser real.
 *
 * Exigir verificación de email eleva el costo del ataque (requiere bandeja de
 * entrada real por cuenta), y el límite diario por referente (ver
 * MAX_DAILY_REFERRAL_XP) acota el impacto aunque el atacante automatice
 * también la verificación. Cada award queda registrado en
 * referral_xp_awards (incluyendo la IP de registro del referido) para que un
 * admin pueda detectar patrones de abuso (muchas cuentas referidas desde la
 * misma IP) y revertir manualmente — no hay reversión automática, es una
 * decisión de producto: un false-positive automático penalizaría un
 * referente legítimo.
 *
 * Auto-descubierto por Laravel (handle() tipado con el evento, sin registro
 * manual) — mismo mecanismo que App\Listeners\LogFailedQueueJobListener.
 */
class AwardReferralXpOnVerifiedListener
{
    public function __construct(private readonly ReferralAwardService $awards)
    {
    }

    public function handle(Verified $event) : void
    {
        $user = $event->user;
        if (! $user instanceof User || ! $user->referred_by_user_id) {
            return;
        }

        // Idempotente, con tope diario por premios, misma IP en revisión y XP + registro en una sola transacción.
        $this->awards->awardForVerifiedUser($user);
    }
}
