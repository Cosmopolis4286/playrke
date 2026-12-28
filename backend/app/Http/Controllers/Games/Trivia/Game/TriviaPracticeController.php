<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Services\TriviaPracticeService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Práctica de Trivia contra bots: la pantalla y sus acciones (empezar, pedir pregunta, responder). Sin dinero. */
final class TriviaPracticeController extends Controller
{
    public function answer(Request $request, TriviaPracticeService $practice) : JsonResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'string', 'max:20'],
            'selected_option_index' => ['required', 'integer', 'min:-1', 'max:3'],
        ]);

        $result = $practice->answer((string) $request->user()->id, $data['question_id'], (int) $data['selected_option_index']);

        return $result
            ? response()->json(['success' => true] + $result)
            : response()->json(['success' => false, 'message' => 'Esa pregunta ya no está en curso.'], 409);
    }

    public function begin(Request $request, TriviaPracticeService $practice) : JsonResponse
    {
        $question = $practice->begin((string) $request->user()->id);

        return $question
            ? response()->json(['success' => true, 'question' => $question])
            : response()->json(['success' => false, 'message' => 'No hay una pregunta pendiente.'], 409);
    }

    public function show(Request $request, TriviaPracticeService $practice) : Response
    {
        return Inertia::render('Games/Trivia/Practice', ['practice' => $practice->state((string) $request->user()->id)]);
    }

    public function start(Request $request, TriviaPracticeService $practice) : JsonResponse
    {
        $data = $request->validate(['level' => ['required', Rule::in(TriviaPracticeService::LEVELS)]]);

        return $practice->start((string) $request->user()->id, $data['level']) !== null
            ? response()->json(['success' => true])
            : response()->json(['success' => false, 'message' => 'No se puede empezar ahora: revisa el límite diario o vuelve más tarde.'], 409);
    }
}
