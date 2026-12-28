<?php

namespace App\Services\Roles;

use App\Contracts\Roles\RoleUserRepositoryInterface;
use App\Exceptions\Domain\Roles\RoleResolutionException;

/**
 * Servicio de dominio encargado de resolver el rol activo de un usuario.
 */
final class RoleUserService
{
    /** @var array<int, string> */
    private array $memo = [];

    private ?int $memoRequestId = null;

    public function __construct(
        private readonly RoleUserRepositoryInterface $roleUserRepository,
    ) {
    }

    /**
     * Obtiene el prefijo del rol activo del usuario.
     *
     * El prefijo se utiliza normalmente para:
     *  - Namespacing de permisos
     *  - Ruteo por contexto
     *  - Resolución de entidades por rol
     *
     * @param int $userId identificador del usuario
     *
     * @return string prefijo del rol activo en minúsculas
     *
     * @throws RoleResolutionException si el usuario no tiene un rol activo válido
     *                                 o el rol no define un prefijo
     */
    public function getActiveUserRolePrefix(int $userId) : string
    {
        // Se resuelve una vez por petición (la barra lateral, el menú y los controladores lo piden varias veces).
        if (! config('performance.memoize_roles', true)) {
            return $this->resolveActiveUserRolePrefix($userId);
        }

        $request = request();
        if ($this->memoRequestId !== spl_object_id($request)) {
            $this->memoRequestId = spl_object_id($request);
            $this->memo = [];
        }

        return $this->memo[$userId] ??= $this->resolveActiveUserRolePrefix($userId);
    }

    private function resolveActiveUserRolePrefix(int $userId) : string
    {
        $role = $this->roleUserRepository
            ->getActiveByUser($userId)
            ->first(fn ($roleUser) => ! empty($roleUser->role?->prefix))
            ?->role
            ?->prefix;

        if (! $role) {
            throw RoleResolutionException::invalidOrUnidentified();
        }

        return strtolower($role);
    }
}
