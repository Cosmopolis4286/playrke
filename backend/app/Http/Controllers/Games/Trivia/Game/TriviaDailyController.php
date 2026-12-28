<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Services\TriviaDailyChallengeService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Reto diario de Trivia: la pantalla y sus tres acciones (empezar/siguiente, responder). Sin dinero. */
final class TriviaDailyController extends Controller
{
    public function answer(Request $request, TriviaDailyChallengeService $daily) : JsonResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'string', 'max:20'],
            'selected_option_index' => ['required', 'integer', 'min:-1', 'max:3'],
        ]);

        $result = $daily->answer((string) $request->user()->id, $data['question_id'], (int) $data['selected_option_index']);

        return $result
            ? response()->json(['success' => true] + $result)
            : response()->json(['success' => false, 'message' => 'Esa pregunta ya no está en curso.'], 409);
    }

    /** Empieza el intento o pide la pregunta siguiente (el tiempo de cada pregunta corre desde que llega). */
    public function begin(Request $request, TriviaDailyChallengeService $daily) : JsonResponse
    {
        $question = $daily->begin((string) $request->user()->id);

        return $question
            ? response()->json(['success' => true, 'question' => $question])
            : response()->json(['success' => false, 'message' => 'No hay una pregunta pendiente.'], 409);
    }

    public function show(Request $request, TriviaDailyChallengeService $daily) : Response
    {
        return Inertia::render('Games/Trivia/Daily', ['daily' => $daily->state((string) $request->user()->id)]);
    }
}
