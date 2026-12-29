<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Services\TriviaAnswerSubmissionService;
use App\Domains\Games\Trivia\Services\TriviaIntegrityService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Recibe y valida las respuestas de los jugadores durante una partida activa.
 * Ruta: POST /trivia-game/game/{gameId}/answer
 *
 * Lógica de avance automático:
 *   Después de guardar la respuesta se comprueba si todos los jugadores del juego
 *   ya respondieron la pregunta actual. Si sí → se envía la siguiente pregunta
 *   (o se finaliza el juego si era la última).
 *   Esto elimina la necesidad de un botón manual "Siguiente pregunta".
 */
final class TriviaAnswerController extends Controller
{
    public function __construct(
        private readonly GameStateRepositoryInterface $stateRepository,
    ) {
    }

    /**
     * Resultado propio de la pregunta recién cerrada. Cada cliente lo pide al recibir el cierre (con un pequeño desfase):
     * emitirlo jugador por jugador eran hasta 1000 envíos seguidos por pregunta en un solo job.
     * Solo sirve la pregunta activa ya cerrada: antes del cierre revelaría la respuesta correcta.
     */
    public function result(Request $request, string $gameId) : JsonResponse
    {
        $request->validate(['question_id' => ['required', 'string', 'max:40']]);

        $gameState = $this->stateRepository->getState($gameId);
        $userId = (string) Auth::id();
        $pgsql = DB::connection('pgsql_trivia');

        $enrolled = $gameState && $pgsql->table('trivia_participants')
            ->where('room_id', $gameState->roomId)->where('user_id', $userId)
            ->whereNull('deleted_at')->whereIn('status', ['registered', 'confirmed', 'playing', 'eliminated', 'winner'])
            ->exists();
        if (! $enrolled) {
            return response()->json(['success' => false, 'message' => 'Partida no encontrada.'], 404);
        }

        $questionId = (string) $request->input('question_id');
        $question = $this->stateRepository->getCurrentQuestion($gameId);
        $activeId = (string) ($question['question_id'] ?? $question['id'] ?? '');
        if (! $question || $questionId !== $activeId) {
            return response()->json(['success' => false, 'message' => 'Pregunta no disponible.'], 410);
        }
        if (empty($question['closed_at_ms'])) {
            return response()->json(['success' => false, 'message' => 'La pregunta sigue abierta.'], 425);
        }

        $answer = $pgsql->table('trivia_answers')
            ->where('game_id', $gameId)->where('player_id', $userId)->where('question_id', $questionId)
            ->whereNull('deleted_at')->first(['is_correct', 'points_earned']);
        $score = (int) $pgsql->table('trivia_scores')->where('game_id', $gameId)->where('player_id', $userId)->value('final_score');

        return response()->json([
            'success' => true,
            'question_id' => $questionId,
            'answered' => $answer !== null,
            'is_correct' => (bool) ($answer->is_correct ?? false),
            'points_earned' => (int) ($answer->points_earned ?? 0),
            'correct_option_index' => (int) ($question['correct_answer'] ?? $question['correct_option_index'] ?? 0),
            'current_score' => $score,
        ]);
    }

    public function store(Request $request, string $gameId, TriviaAnswerSubmissionService $submissions) : JsonResponse
    {
        $request->validate([
            'question_id' => ['required', 'string'],
            'selected_option_index' => ['required', 'integer', 'min:-1', 'max:3'],
            'response_time_ms' => ['required', 'integer', 'min:0'],
            'client_id' => ['nullable', 'string', 'max:64'],
            'network_type' => ['nullable', 'string', 'max:10'],
            // Señal débil anti-trampa (ver TriviaIntegrityService::TAB_AWAY). Un valor fuera de rango se ignora, no rechaza la respuesta.
            'blur_count' => ['nullable', 'integer', 'min:0', 'max:50'],
            'hidden_ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
        ]);

        $result = $submissions->submit($gameId, (string) Auth::id(), [
            'question_id' => (string) $request->input('question_id'),
            'selected_option_index' => (int) $request->input('selected_option_index'),
            'response_time_ms' => (int) $request->input('response_time_ms'),
            'client_id' => $request->input('client_id'),
            'network_type' => $request->input('network_type'),
            'blur_count' => $request->filled('blur_count') ? (int) $request->input('blur_count') : null,
            'hidden_ms' => $request->filled('hidden_ms') ? (int) $request->input('hidden_ms') : null,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json($result['body'], $result['http']);
    }
}
