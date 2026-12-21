<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Enums\TriviaBattleAbility;
use App\Domains\Games\Trivia\Services\TriviaBattleAbilityService;
use App\Exceptions\Domain\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Activa una habilidad de Trivia Battle durante la pregunta abierta.
 * Ruta: POST /trivia-game/game/{gameId}/battle/ability
 *
 * Idempotente por `idempotency_key`: repetir la solicitud no vuelve a cobrar.
 * Toda la validación vive en TriviaBattleAbilityService; aquí solo se valida
 * el formato de la entrada.
 */
final class TriviaBattleAbilityController extends Controller
{
    public function __construct(
        private readonly TriviaBattleAbilityService $abilities,
    ) {
    }

    public function store(Request $request, string $gameId) : JsonResponse
    {
        $validated = $request->validate([
            'ability' => ['required', 'string', 'in:' . implode(',', array_map(fn (TriviaBattleAbility $a) => $a->value, TriviaBattleAbility::cases()))],
            'target_player_id' => ['nullable', 'string', 'max:20'],
            'question_id' => ['required', 'string', 'max:64'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        try {
            $result = $this->abilities->activate(
                gameId: $gameId,
                userId: (string) Auth::id(),
                ability: TriviaBattleAbility::from($validated['ability']),
                targetId: $validated['target_player_id'] ?? null,
                questionId: $validated['question_id'],
                idempotencyKey: $validated['idempotency_key'],
            );
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus());
        }

        return response()->json(['success' => true] + $result);
    }
}
