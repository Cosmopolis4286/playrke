<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Models\TriviaQuestionReport;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * El jugador reporta una pregunta que acaba de jugar (respuesta incorrecta, confusa…). Solo quien respondió esa
 * pregunta en esa partida puede reportarla, y una sola vez. El reporte no cambia el resultado de la partida.
 */
final class TriviaQuestionReportController extends Controller
{
    public function store(Request $request, string $gameId) : JsonResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'string', 'max:20'],
            'reason' => ['required', Rule::in(TriviaQuestionReport::REASONS)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $userId = (string) $request->user()->id;
        $pgsql = DB::connection('pgsql_trivia');

        $played = $pgsql->table('trivia_answers')
            ->where('game_id', $gameId)->where('player_id', $userId)->where('question_id', $data['question_id'])
            ->whereNull('deleted_at')->exists();

        if (! $played) {
            return response()->json(['success' => false, 'message' => 'Solo puedes reportar preguntas que jugaste.'], 403);
        }

        $report = TriviaQuestionReport::query()->firstOrCreate(
            ['question_id' => $data['question_id'], 'user_id' => $userId],
            ['game_id' => $gameId, 'reason' => $data['reason'], 'note' => filled($data['note'] ?? null) ? trim($data['note']) : null],
        );

        return response()->json(['success' => true, 'already_reported' => ! $report->wasRecentlyCreated]);
    }
}
