<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Question;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaQuestionReport;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Revisión de los reportes que los jugadores hacen sobre preguntas del banco. Agrupa por pregunta, con cuántas personas
 * la reportaron, por qué motivo y las notas. No muestra quién reportó (para que no haya represalias ni se descarte un
 * reporte por quién lo hizo). Un reporte nunca desactiva la pregunta solo: lo decide una persona desde aquí.
 */
final class TriviaQuestionReportReviewController extends Controller
{
    private const MAX_NOTES = 5;
    private const MAX_QUESTIONS = 100;

    public function index(Request $request) : Response
    {
        $this->authorize('viewAny', TriviaQuestion::class);

        $status = $request->query('status') === 'resolved' ? 'resolved' : 'open';
        $pg = DB::connection('pgsql_trivia');
        $scope = fn ($q) => $status === 'open' ? $q->whereNull('resolved_at') : $q->whereNotNull('resolved_at');

        $groups = $scope($pg->table('trivia_question_reports'))
            ->selectRaw('question_id, COUNT(*) AS total, MAX(created_at) AS last_at')
            ->groupBy('question_id')->orderByDesc('total')->orderByDesc('last_at')->limit(self::MAX_QUESTIONS)->get();

        $questions = TriviaQuestion::query()->whereIn('id', $groups->pluck('question_id'))->get()->keyBy(fn ($q) => (string) $q->id);
        $reports = $scope($pg->table('trivia_question_reports'))->whereIn('question_id', $groups->pluck('question_id'))
            ->orderByDesc('created_at')->get(['question_id', 'reason', 'note', 'created_at'])->groupBy('question_id');

        $items = $groups->map(function($g) use ($questions, $reports) {
            $question = $questions[(string) $g->question_id] ?? null; // una pregunta eliminada ya no se revisa
            if (! $question) {
                return null;
            }
            $mine = $reports[$g->question_id] ?? collect();

            return [
                'id' => (string) $question->id,
                'text' => $question->question_text,
                'options' => array_values($question->options),
                'correct_option_index' => (int) $question->correct_option_index,
                'explanation' => $question->explanation,
                'difficulty' => $question->difficulty,
                'is_active' => (bool) $question->is_active,
                'total' => (int) $g->total,
                'reasons' => $mine->countBy('reason')->all(),
                'notes' => $mine->whereNotNull('note')->take(self::MAX_NOTES)->map(fn ($r) => ['note' => $r->note, 'at' => (string) $r->created_at])->values()->all(),
                'last_at' => (string) $g->last_at,
            ];
        })->filter()->values();

        return Inertia::render('Games/Trivia/Admin/QuestionReports', [
            'items' => $items,
            'status' => $status,
            'counts' => [
                'open' => (int) $pg->table('trivia_question_reports')->whereNull('resolved_at')->distinct()->count('question_id'),
                'resolved' => (int) $pg->table('trivia_question_reports')->whereNotNull('resolved_at')->distinct()->count('question_id'),
            ],
        ]);
    }

    /** Da por revisados los reportes abiertos de la pregunta, sin tocar la pregunta (p. ej. el reporte no tenía razón). */
    public function resolve(string $questionId) : RedirectResponse
    {
        $question = TriviaQuestion::findOrFail($questionId);
        $this->authorize('update', $question);

        $closed = TriviaQuestionReport::query()->where('question_id', $questionId)->whereNull('resolved_at')->update(['resolved_at' => now()]);

        return back()->with('flash', ['type' => 'success', 'message' => $closed > 0 ? 'Reportes marcados como revisados.' : 'No había reportes abiertos.']);
    }
}
