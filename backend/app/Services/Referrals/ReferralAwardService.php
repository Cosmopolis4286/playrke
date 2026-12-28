<?php

namespace App\Services\Referrals;

use App\Models\ReferralXpAward;
use App\Models\User;
use App\Models\UserSecurityEvent;
use App\Services\Security\SecurityEventRecorder;
use App\Services\User\UserLevelService;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Premios de XP por referido verificado.
 *
 * - Un solo premio por referido (índice único + comprobación previa): reenviar el evento no premia dos veces.
 * - El tope diario cuenta PREMIOS (no usuarios verificados) con el referente bloqueado, y el XP y la fila del premio se
 *   confirman en la misma transacción.
 * - Mismo IP de registro que el referente: el premio se crea "pending_review" SIN XP; un admin lo aprueba o rechaza.
 * - Un admin puede revertir un premio dado: se resta el XP (puede bajar de nivel) y queda registrado.
 */
final class ReferralAwardService
{
    public const MAX_DAILY_AWARDS = 10;

    public function __construct(
        private readonly UserLevelService $levels,
        private readonly SecurityEventRecorder $security,
    ) {
    }

    /** Aprueba un premio en revisión: entrega el XP. */
    public function approve(ReferralXpAward $award, User $admin) : void
    {
        DB::transaction(function() use ($award, $admin) {
            $locked = $this->lockInStatus($award, ReferralXpAward::STATUS_PENDING_REVIEW);
            $referrer = $this->referrerOf($locked);
            $this->giveXp($referrer, $locked);
            $locked->update(['review_status' => ReferralXpAward::STATUS_GRANTED, 'reviewed_by' => (string) $admin->id, 'reviewed_at' => now()]);
        });
    }

    /**
     * Recibe el evento de correo verificado del referido. Devuelve el premio creado (o null si no corresponde).
     */
    public function awardForVerifiedUser(User $referred) : ?ReferralXpAward
    {
        if (! $referred->referred_by_user_id) {
            return null;
        }

        try {
            return DB::transaction(function() use ($referred) {
                // El referente bloqueado serializa verificaciones simultáneas (tope diario sin carreras).
                $referrer = User::whereKey($referred->referred_by_user_id)->lockForUpdate()->first();
                if (! $referrer || ! $referrer->isActive()) {
                    return null;
                }

                if (ReferralXpAward::where('referred_user_id', $referred->id)->exists()) {
                    return null;
                }

                $today = ReferralXpAward::where('referrer_id', $referrer->id)->where('created_at', '>=', today())->count();
                if ($today >= self::MAX_DAILY_AWARDS) {
                    Log::info('[Referidos] Límite diario de premios alcanzado.', ['referrer_id' => (string) $referrer->id, 'referred_user_id' => (string) $referred->id]);

                    return null;
                }

                $xp = $this->levels->calculateXpReward('referral_signup');
                $sameIp = $referred->registration_ip !== null && $referred->registration_ip === $referrer->registration_ip;

                $award = ReferralXpAward::create([
                    'referrer_id' => $referrer->id,
                    'referred_user_id' => $referred->id,
                    'xp_amount' => $xp,
                    'review_status' => $sameIp ? ReferralXpAward::STATUS_PENDING_REVIEW : ReferralXpAward::STATUS_GRANTED,
                    'referred_registration_ip' => $referred->registration_ip,
                ]);

                if (! $sameIp) {
                    $this->giveXp($referrer, $award, "Referido verificado: {$referred->username}");
                }

                return $award;
            });
        } catch (UniqueConstraintViolationException) {
            return null; // otro proceso ya premió a este referido
        } catch (Throwable $e) {
            Log::warning('[Referidos] No se pudo otorgar el premio de referido: ' . $e->getMessage(), ['referred_user_id' => (string) $referred->id]);

            return null;
        }
    }

    /** Rechaza un premio en revisión: queda registrado y no da XP. */
    public function reject(ReferralXpAward $award, User $admin, ?string $reason = null) : void
    {
        DB::transaction(function() use ($award, $admin, $reason) {
            $locked = $this->lockInStatus($award, ReferralXpAward::STATUS_PENDING_REVIEW);
            $locked->update([
                'review_status' => ReferralXpAward::STATUS_REJECTED,
                'reviewed_by' => (string) $admin->id,
                'reviewed_at' => now(),
                'revoked_reason' => $reason,
            ]);
        });
    }

    /** Revierte un premio dado: resta el XP y lo marca revocado. */
    public function revoke(ReferralXpAward $award, User $admin, string $reason) : void
    {
        $referrer = DB::transaction(function() use ($award, $admin, $reason) {
            $locked = $this->lockInStatus($award, ReferralXpAward::STATUS_GRANTED);
            if ($locked->revoked_at !== null) {
                throw new DomainException('Este premio ya fue revertido.');
            }

            $referrer = $this->referrerOf($locked);
            $this->levels->revertXp($referrer, (int) $locked->xp_amount, "Premio de referido revertido ({$locked->id}): {$reason}");
            $locked->update(['revoked_at' => now(), 'revoked_by' => (string) $admin->id, 'revoked_reason' => $reason]);

            return $referrer;
        });

        $this->security->record($referrer, UserSecurityEvent::REFERRAL_AWARD_REVOKED, null, ['award_id' => (string) $award->id, 'by' => (string) $admin->id]);
    }

    private function giveXp(User $referrer, ReferralXpAward $award, ?string $reason = null) : void
    {
        $result = $this->levels->addXpToUser($referrer, (int) $award->xp_amount, $reason ?? "Premio de referido aprobado ({$award->id})", \App\Models\XpTransaction::SOURCE_REFERRAL);
        if (! ($result['success'] ?? false)) {
            // Se propaga para deshacer la fila del premio: nunca queda un premio "dado" sin XP.
            throw new DomainException('No se pudo entregar el XP del premio.');
        }
    }

    private function lockInStatus(ReferralXpAward $award, string $status) : ReferralXpAward
    {
        $locked = ReferralXpAward::whereKey($award->id)->lockForUpdate()->firstOrFail();
        if ($locked->review_status !== $status) {
            throw new DomainException('El premio ya no está en el estado esperado (' . $locked->review_status . ').');
        }

        return $locked;
    }

    private function referrerOf(ReferralXpAward $award) : User
    {
        $referrer = $award->referrer_id ? User::find($award->referrer_id) : null;
        if (! $referrer) {
            throw new DomainException('El referente ya no existe.');
        }

        return $referrer;
    }
}
