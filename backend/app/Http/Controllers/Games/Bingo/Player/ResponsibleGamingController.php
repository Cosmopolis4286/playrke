<?php

namespace App\Http\Controllers\Games\Bingo\Player;

use App\Http\Controllers\Controller;
use App\Services\Games\ResponsibleGamingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Juego responsable (jugador): límites de gasto propios y autoexclusión.
 */
final class ResponsibleGamingController extends Controller
{
    public function __construct(private readonly ResponsibleGamingService $service)
    {
    }

    /** GET /bingo/responsible-gaming — página del jugador. */
    public function page() : Response
    {
        return Inertia::render('Games/Bingo/ResponsibleGaming', ['title' => 'Juego responsable']);
    }

    /** GET /bingo/responsible-gaming/data — límites vigentes, pendientes y gasto del periodo. */
    public function show() : JsonResponse
    {
        return response()->json($this->service->state((string) Auth::id()));
    }

    /** PUT /bingo/responsible-gaming/limits — bajar rige ya; subir/quitar espera 24 h. */
    public function update(Request $request) : JsonResponse
    {
        $data = $request->validate([
            'daily' => 'sometimes|nullable|numeric|min:1|max:1000000',
            'weekly' => 'sometimes|nullable|numeric|min:1|max:1000000',
            'monthly' => 'sometimes|nullable|numeric|min:1|max:1000000',
        ]);

        return response()->json($this->service->setLimits((string) Auth::id(), $data));
    }

    /** POST /bingo/responsible-gaming/self-exclude — pausa de compras; no se puede acortar. */
    public function selfExclude(Request $request) : JsonResponse
    {
        $data = $request->validate([
            'days' => ['required', 'integer', Rule::in(ResponsibleGamingService::EXCLUSION_DAYS)],
        ]);

        return response()->json($this->service->selfExclude((string) Auth::id(), (int) $data['days']));
    }
}
