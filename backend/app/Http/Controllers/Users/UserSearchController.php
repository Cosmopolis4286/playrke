<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\PermissionService;
use App\Support\Search\SearchTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Búsqueda ligera de usuarios para selectores async (ej. anfitrión de sala
 * privada de Bingo). Reutilizable por cualquier feature que necesite un
 * picker de usuarios — no acoplado a un dominio de juego específico.
 */
class UserSearchController extends Controller
{
    private const LIMIT = 15;

    /**
     * @return JsonResponse {data: {value: string, label: string}[]}
     */
    public function search(Request $request) : JsonResponse
    {
        if (! PermissionService::checkPrefix(['superadmin', 'admin', 'commerce', 'customer'])) {
            abort(403);
        }

        $term = SearchTerm::clean($request->query('search'), 1) ?? '';
        // Solo administración busca por correo y nombre real y los ve en la etiqueta; el resto, solo por username.
        $isStaff = PermissionService::checkPrefix(['superadmin', 'admin']);
        $columns = $isStaff ? ['username', 'email', 'first_name', 'last_name'] : ['username'];
        $base = fn () => User::query()->select(['id', 'username', 'first_name', 'last_name', 'email']);
        // Escapa % y _ del término: el usuario escribe texto, no un patrón.
        $like = SearchTerm::escape($term);

        if ($term === '') {
            $users = $base()->orderBy('username')->limit(self::LIMIT)->get();
        } else {
            // Por PREFIJO (con índice): ~0,5 ms con 300 000 usuarios. Antes era "contiene" (%t%): 645 ms sin coincidencias.
            $users = $base()
                ->where(function($q) use ($columns, $like) {
                    foreach ($columns as $column) {
                        $q->orWhere($column, 'like', "{$like}%");
                    }
                })
                ->orderBy('username')
                ->limit(self::LIMIT)
                ->get();
        }

        return $this->handleServiceJson(fn () => [
            'data' => $users->map(fn (User $user) => [
                'value' => (string) $user->id,
                'label' => $isStaff ? trim("{$user->username} ({$user->first_name} {$user->last_name})") : $user->username,
            ])->values(),
        ]);
    }
}
