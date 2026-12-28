<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Game;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaQuestionReport;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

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

        if ($report->wasRecentlyCreated) {
            $this->alertAdmins($data['question_id']);
        }

        return response()->json(['success' => true, 'already_reported' => ! $report->wasRecentlyCreated]);
    }

    /**
     * Avisa a los admins UNA vez cuando la pregunta llega al umbral de reportes sin revisar (no con cada reporte: un
     * jugador molesto o una pregunta popular inundarían la bandeja). Tras revisarla, la cuenta vuelve a empezar.
     * Un fallo al avisar nunca debe impedir que el jugador reporte.
     */
    private function alertAdmins(string $questionId) : void
    {
        $threshold = (int) config('trivia.reports.notify_at');
        if ($threshold < 1) {
            return;
        }

        try {
            $open = TriviaQuestionReport::query()->where('question_id', $questionId)->whereNull('resolved_at')->count();
            $question = TriviaQuestion::query()->find($questionId);
            if ($open !== $threshold || ! $question) {
                return;
            }

            $notifications = app(NotificationService::class);
            User::query()->whereHas('roles', fn ($q) => $q->whereIn('prefix', ['admin', 'superadmin']))->pluck('id')
                ->each(fn ($adminId) => $notifications->createTriviaQuestionReportedNotification((string) $adminId, (string) $question->question_text, $open));
        } catch (Throwable $e) {
            Log::warning('[trivia] No se pudo avisar a los admins de una pregunta reportada', ['question_id' => $questionId, 'message' => $e->getMessage()]);
        }
    }
}
