<?php

namespace App\Http\Controllers\Roles\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Roles\Admin\SellerLinkRenewalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Delegar a vendedores el permiso de regenerar los enlaces de sus
 * compradores externos. Lo gestionan el admin y quienes están por encima del
 * vendedor en la jerarquía (ver SellerLinkRenewalService::canManage()).
 */
final class SellerLinkRenewalController extends Controller
{
    public function __construct(private readonly SellerLinkRenewalService $service)
    {
    }

    public function index(Request $request) : JsonResponse
    {
        $request->validate(['search' => 'nullable|string|max:100']);

        return response()->json([
            'sellers' => $this->service->listFor($request->user(), $request->input('search')),
        ]);
    }

    public function update(Request $request, string $sellerUser) : JsonResponse
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'expires_at' => 'nullable|date|after:now',
            'reason' => 'nullable|string|max:255',
        ]);

        $target = User::findOrFail($sellerUser);

        abort_unless($this->service->canManage($request->user(), $target), 403, 'No puedes gestionar a este vendedor.');

        $this->service->setEnabled($target, (bool) $data['enabled'], $data['expires_at'] ?? null, $data['reason'] ?? null);

        return response()->json(['message' => $data['enabled'] ? 'Permiso concedido' : 'Permiso revocado']);
    }
}
