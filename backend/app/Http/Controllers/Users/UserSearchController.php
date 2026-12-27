<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\PermissionService;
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

        $term = trim((string) $request->query('search', ''));

        $columns = ['username', 'email', 'first_name', 'last_name'];
        $base = fn () => User::query()->select(['id', 'username', 'first_name', 'last_name', 'email']);
        // Escapa % y _ del término: el usuario escribe texto, no un patrón.
        $like = addcslashes($term, '\\%_');

        if ($term === '') {
            $users = $base()->orderBy('username')->limit(self::LIMIT)->get();
        } else {
            // Por PREFIJO de username, email, nombre o apellido (los cuatro con índice): ~0,5 ms con 300 000 usuarios.
            // Antes era "contiene" (%t%), que recorría la tabla en cada tecla: 645 ms sin coincidencias.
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
                'label' => trim("{$user->username} ({$user->first_name} {$user->last_name})"),
            ])->values(),
        ]);
    }
}
