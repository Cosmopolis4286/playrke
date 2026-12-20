<?php

namespace App\Services\Roles\Admin;

use App\Models\Roles\Commerce;
use App\Models\Roles\Seller;
use App\Models\Roles\Subsidiary;
use App\Models\User;
use App\Models\UserSpecificPermissionGrant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Delegación del permiso `external-players.regenerate-link` a vendedores.
 *
 * Regenerar el enlace de un comprador externo invalida el anterior, así que
 * no es algo que todo vendedor tenga por defecto: lo concede por vendedor un
 * admin o un usuario por encima de él en la jerarquía (su comercializadora o
 * su agencia). Se guarda como grant específico (user_specific_permission_grants),
 * lo que da auditoría, vencimiento opcional y revocación sin tocar el resto
 * de permisos del vendedor — a diferencia del editor general de permisos por
 * usuario, que es solo de superadmin y reemplaza el conjunto completo.
 */
final class SellerLinkRenewalService
{
    public const PERMISSION = 'external-players.regenerate-link';

    /**
     * ¿Puede $actor conceder o quitar el permiso a $sellerUser?
     * Admin/superadmin: cualquiera. Comercio/agencia: solo vendedores de su
     * propio árbol, y únicamente si ellos mismos pueden gestionar jugadores
     * externos (no se puede delegar lo que no se tiene).
     */
    public function canManage(User $actor, User $sellerUser) : bool
    {
        if ($this->isAdminLike($actor)) {
            return $this->sellerFor($sellerUser) !== null;
        }

        $seller = $this->sellerFor($sellerUser);

        if (! $seller || ! $actor->hasPermissionTo('external-players.manage')) {
            return false;
        }

        if ($actor->hasRole('commerce')) {
            return (string) $seller->resolveCommerce()?->user_id === (string) $actor->id;
        }

        if ($actor->hasRole('subsidiary')) {
            return $seller->subsidiary_id !== null
                && Subsidiary::where('id', $seller->subsidiary_id)->where('user_id', $actor->id)->exists();
        }

        return false;
    }

    /**
     * Vendedores que $actor puede gestionar, con el estado del permiso.
     *
     * @return list<array{user_id: string, name: string, email: string|null, enabled: bool, via_role: bool, expires_at: string|null}>
     */
    public function listFor(User $actor, ?string $search = null, int $limit = 100) : array
    {
        $query = Seller::query()->with(['user:id,first_name,last_name,email', 'user.roles.permissions']);

        if (! $this->isAdminLike($actor)) {
            $query->whereIn('user_id', $this->ownTreeUserIds($actor));
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $query->whereHas('user', fn ($q) => $q->where(fn ($w) => $w
                ->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('email', 'like', $term)));
        }

        $sellers = $query->limit($limit)->get();

        $grants = UserSpecificPermissionGrant::query()
            ->active()
            ->where('permission_name', self::PERMISSION)
            ->whereIn('user_id', $sellers->pluck('user_id'))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()
            ->keyBy(fn ($grant) => (string) $grant->user_id);

        return $sellers
            ->filter(fn (Seller $seller) => $seller->user !== null)
            ->map(function(Seller $seller) use ($grants) {
                $user = $seller->user;
                $grant = $grants->get((string) $user->id);
                // Heredado por rol (matriz de permisos): no se revoca desde aquí.
                $viaRole = $user->roles->flatMap->permissions->contains('name', self::PERMISSION);

                return [
                    'user_id' => (string) $user->id,
                    'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
                    'email' => $user->email,
                    'enabled' => $grant !== null || $viaRole,
                    'via_role' => $viaRole,
                    'expires_at' => $grant?->expires_at?->toISOString(),
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();
    }

    /**
     * Concede (con vencimiento opcional) o revoca el permiso. Idempotente.
     * Solo toca este permiso: el resto de grants del vendedor queda igual.
     */
    public function setEnabled(User $sellerUser, bool $enabled, ?string $expiresAt = null, ?string $reason = null) : void
    {
        DB::transaction(function() use ($sellerUser, $enabled, $expiresAt, $reason) {
            $current = $sellerUser->specificPermissionGrants()
                ->active()
                ->where('permission_name', self::PERMISSION)
                ->first();

            if (! $enabled) {
                $current?->update([
                    'revoked_at' => now(),
                    'revoked_reason' => UserSpecificPermissionGrant::REVOKED_REASON_MANUAL,
                ]);

                return;
            }

            $expires = $expiresAt ? Carbon::parse($expiresAt) : null;

            if ($current) {
                $current->update(['expires_at' => $expires, 'expiring_notified_at' => null]);

                return;
            }

            $sellerUser->specificPermissionGrants()->create([
                'permission_name' => self::PERMISSION,
                'granted_by' => Auth::id(),
                'reason' => $reason,
                'expires_at' => $expires,
            ]);
        });
    }

    private function isAdminLike(User $user) : bool
    {
        return $user->hasRole('admin') || $user->hasRole('superadmin');
    }

    /**
     * user_id de los vendedores bajo $actor (comercio: directos + los de sus
     * agencias; agencia: los suyos). Vacío si el actor no tiene árbol.
     *
     * @return list<string>
     */
    private function ownTreeUserIds(User $actor) : array
    {
        if ($actor->hasRole('commerce')) {
            $commerce = Commerce::where('user_id', $actor->id)->first();

            if (! $commerce) {
                return [];
            }

            $subsidiaryIds = Subsidiary::where('commerce_id', $commerce->id)->pluck('id');

            return Seller::query()
                ->where(fn ($q) => $q->where('manager_user_id', $actor->id)->orWhereIn('subsidiary_id', $subsidiaryIds))
                ->pluck('user_id')
                ->map(fn ($id) => (string) $id)
                ->all();
        }

        if ($actor->hasRole('subsidiary')) {
            $subsidiary = Subsidiary::where('user_id', $actor->id)->first();

            return $subsidiary
                ? Seller::where('subsidiary_id', $subsidiary->id)->pluck('user_id')->map(fn ($id) => (string) $id)->all()
                : [];
        }

        return [];
    }

    private function sellerFor(User $sellerUser) : ?Seller
    {
        return Seller::where('user_id', $sellerUser->id)->first();
    }
}
