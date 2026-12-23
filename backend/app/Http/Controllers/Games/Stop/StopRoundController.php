<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Exceptions\Domain\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Acciones de un jugador dentro de una ronda: escribir una respuesta y pulsar ¡STOP!. */
final class StopRoundController extends Controller
{
    public function __construct(
        private readonly StopRoundService $rounds,
        private readonly StopGameRunner $runner,
    ) {
    }

    /** Guarda (o borra, con texto vacío) la respuesta de una categoría. Toda la validación vive en el dominio. */
    public function answer(Request $request, string $roundId) : JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['required', 'string', 'max:30'],
            'text' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $this->rounds->saveAnswer($roundId, (string) Auth::id(), $data['category_id'], (string) ($data['text'] ?? ''));
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus());
        }

        return response()->json(['success' => true]);
    }

    public function stop(string $roundId) : JsonResponse
    {
        try {
            $this->runner->pressStop($roundId, (string) Auth::id());
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus());
        }

        return response()->json(['success' => true]);
    }
}
