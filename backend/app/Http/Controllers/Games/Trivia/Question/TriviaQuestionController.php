<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Question;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Services\TriviaQuestionValidator;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Controlador: Banco de Preguntas de Trivia.
 *
 * Gestiona el CRUD del banco global de preguntas (trivia_questions).
 * roomId="all" → banco completo sin filtro de sala.
 */
final class TriviaQuestionController extends Controller
{
    private const DIFFICULTIES = ['easy', 'medium', 'hard'];

    /**
     * Formulario de creación.
     */
    public function create(string $roomId) : Response
    {
        $this->authorize('create', TriviaQuestion::class);

        $categories = TriviaQuestion::select('category')
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        return Inertia::render('Games/Trivia/Admin/QuestionsCreate', [
            'roomId' => $roomId,
            'categories' => $categories,
        ]);
    }

    /**
     * Eliminar pregunta (soft delete).
     */
    public function destroy(string $roomId, string $questionId)
    {
        $question = TriviaQuestion::findOrFail($questionId);
        $this->authorize('delete', $question);

        try {
            $question->delete();

            return redirect()
                ->route('trivia-questions.index', $roomId)
                ->with('flash', ['type' => 'success', 'message' => 'Pregunta eliminada correctamente.']);
        } catch (Throwable $e) {
            Log::error('Error al eliminar pregunta de trivia.', [
                'error' => $e->getMessage(),
                'usuario' => Auth::id(),
                'question_id' => $questionId,
            ]);

            return back()->with('flash', ['type' => 'error', 'message' => 'Error al eliminar la pregunta.']);
        }
    }

    /**
     * Formulario de edición.
     */
    public function edit(string $roomId, string $questionId) : Response
    {
        $question = TriviaQuestion::findOrFail($questionId);
        $this->authorize('update', $question);

        $categories = TriviaQuestion::select('category')
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        return Inertia::render('Games/Trivia/Admin/QuestionsEdit', [
            'question' => $question->makeVisible('correct_option_index'),
            'roomId' => $roomId,
            'categories' => $categories,
        ]);
    }

    /**
     * Importación masiva de preguntas (JSON).
     */
    public function import(Request $request, string $roomId)
    {
        $this->authorize('create', TriviaQuestion::class);

        $request->validate([
            'questions' => 'required|array|min:1|max:200',
            'questions.*.question_text' => 'required|string|max:1000',
            'questions.*.options' => 'required|array|min:2|max:4',
            'questions.*.options.*' => 'required|string|max:500',
            'questions.*.correct_option_index' => 'required|integer|min:0|max:3',
            'questions.*.time_limit_seconds' => 'nullable|integer|min:5|max:120',
            'questions.*.points' => 'nullable|integer|min:1|max:1000',
            'questions.*.category' => 'nullable|string|max:50',
            'questions.*.difficulty' => 'nullable|in:easy,medium,hard',
            'questions.*.explanation' => 'nullable|string|max:2000',
        ]);

        // Todo o nada, con el número de fila de cada problema: una pregunta injugable no entra al banco.
        $errors = [];
        $batch = [];
        $toImport = [];
        $skipped = 0;
        foreach ($request->questions as $i => $data) {
            $row = $i + 1;
            foreach (TriviaQuestionValidator::problems($data['options'], (int) $data['correct_option_index']) as $problem) {
                $errors["questions.{$i}"][] = "Fila {$row}: {$problem}";
            }
            $key = TriviaQuestionValidator::normalize($data['question_text']);
            if (isset($batch[$key]) || TriviaQuestionValidator::textExists($data['question_text'])) {
                $skipped++; // ya está en el banco (o repetida en este mismo archivo)

                continue;
            }
            $batch[$key] = true;
            $toImport[] = $data;
        }
        if ($errors !== []) {
            return back()->withErrors(['questions' => array_merge(...array_values($errors))])->withInput();
        }

        try {
            DB::connection('pgsql_trivia')->transaction(function() use ($toImport) {
                foreach ($toImport as $data) {
                    TriviaQuestion::create([
                        'question_text' => $data['question_text'],
                        'options' => array_values($data['options']),
                        'correct_option_index' => $data['correct_option_index'],
                        'time_limit_seconds' => $data['time_limit_seconds'] ?? 15,
                        'points' => $data['points'] ?? 100,
                        'category' => $data['category'] ?? null,
                        'difficulty' => $data['difficulty'] ?? 'medium',
                        'explanation' => $data['explanation'] ?? null,
                        'is_active' => true,
                    ]);
                }
            });

            return redirect()
                ->route('trivia-questions.index', $roomId)
                ->with('flash', ['type' => 'success', 'message' => count($toImport) . ' preguntas importadas correctamente.' . ($skipped > 0 ? " Se omitieron {$skipped} repetidas." : '')]);
        } catch (Throwable $e) {
            Log::error('Error al importar preguntas de trivia.', [
                'error' => $e->getMessage(),
                'usuario' => Auth::id(),
            ]);

            return back()->with('flash', ['type' => 'error', 'message' => 'Error al importar las preguntas.']);
        }
    }

    /**
     * Listar preguntas. roomId="all" → banco global.
     */
    public function index(string $roomId) : Response
    {
        $this->authorize('viewAny', TriviaQuestion::class);

        $query = TriviaQuestion::query()->orderBy('created_at', 'desc');

        // Filtros opcionales via querystring
        if (request('search')) {
            // Los comodines que escribe el usuario (% _ \) se escapan: se busca el texto tal cual.
            $query->where('question_text', 'ilike', '%' . addcslashes(mb_substr((string) request('search'), 0, 100), '\\%_') . '%');
        }
        if (request('category')) {
            $query->where('category', request('category'));
        }
        if (request('difficulty')) {
            $query->where('difficulty', request('difficulty'));
        }
        if (request('active') !== null && request('active') !== '') {
            $query->where('is_active', request('active') === '1');
        }

        $questions = $query->paginate(20)->withQueryString();

        // Reportes de jugadores sin resolver por pregunta (solo las de esta página).
        $reports = DB::connection('pgsql_trivia')->table('trivia_question_reports')
            ->whereIn('question_id', $questions->pluck('id'))->whereNull('resolved_at')
            ->selectRaw('question_id, COUNT(*) AS total')->groupBy('question_id')->pluck('total', 'question_id');
        $questions->getCollection()->each(fn ($q) => $q->setAttribute('reports_count', (int) ($reports[(string) $q->id] ?? 0)));

        // Stats para cards
        // Un solo recorrido con conteos condicionales (antes eran cinco consultas).
        $counts = TriviaQuestion::query()->toBase()->selectRaw("COUNT(*) AS total, COUNT(*) FILTER (WHERE is_active) AS active, COUNT(*) FILTER (WHERE difficulty = 'easy') AS easy, COUNT(*) FILTER (WHERE difficulty = 'medium') AS medium, COUNT(*) FILTER (WHERE difficulty = 'hard') AS hard")->first();
        $stats = [
            'total' => (int) ($counts->total ?? 0),
            'active' => (int) ($counts->active ?? 0),
            'easy' => (int) ($counts->easy ?? 0),
            'medium' => (int) ($counts->medium ?? 0),
            'hard' => (int) ($counts->hard ?? 0),
        ];

        // Categorías disponibles para filtros
        $categories = TriviaQuestion::select('category')
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        return Inertia::render('Games/Trivia/Admin/QuestionsIndex', [
            'questions' => $questions,
            'stats' => $stats,
            'openReports' => (int) DB::connection('pgsql_trivia')->table('trivia_question_reports')->whereNull('resolved_at')->distinct()->count('question_id'),
            'categories' => $categories,
            'filters' => request()->only(['search', 'category', 'difficulty', 'active']),
            'roomId' => $roomId,
        ]);
    }

    /**
     * Guardar nueva pregunta.
     */
    public function store(Request $request, string $roomId)
    {
        $this->authorize('create', TriviaQuestion::class);

        $validated = $request->validate([
            'question_text' => 'required|string|max:1000',
            'options' => 'required|array|min:2|max:4',
            'options.*' => 'required|string|max:500',
            'correct_option_index' => 'required|integer|min:0|max:3',
            'time_limit_seconds' => 'required|integer|min:5|max:120',
            'points' => 'nullable|integer|min:1|max:1000', // sin efecto en el puntaje (lo fija TriviaAnswerScorer): ya no se pide
            'category' => 'nullable|string|max:50',
            'difficulty' => 'required|in:easy,medium,hard',
            'explanation' => 'nullable|string|max:2000',
            'image_url' => 'nullable|url|max:500',
            'is_active' => 'boolean',
        ]);

        if ($errors = $this->integrityErrors($validated)) {
            return back()->withErrors($errors)->withInput();
        }

        try {
            TriviaQuestion::create([
                'question_text' => $validated['question_text'],
                'options' => array_values($validated['options']),
                'correct_option_index' => $validated['correct_option_index'],
                'time_limit_seconds' => $validated['time_limit_seconds'],
                'points' => $validated['points'] ?? 100,
                'category' => $validated['category'] ?? null,
                'difficulty' => $validated['difficulty'],
                'explanation' => $validated['explanation'] ?? null,
                'image_url' => $validated['image_url'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            return redirect()
                ->route('trivia-questions.index', $roomId)
                ->with('flash', ['type' => 'success', 'message' => 'Pregunta creada correctamente.']);
        } catch (Throwable $e) {
            Log::error('Error al crear pregunta de trivia.', [
                'error' => $e->getMessage(),
                'usuario' => Auth::id(),
            ]);

            return back()
                ->withInput()
                ->with('flash', ['type' => 'error', 'message' => 'Error al crear la pregunta. Inténtelo de nuevo.']);
        }
    }

    /**
     * Togglear is_active de una pregunta (PATCH).
     */
    public function toggleActive(string $roomId, string $questionId)
    {
        $question = TriviaQuestion::findOrFail($questionId);
        $this->authorize('toggleActive', TriviaQuestion::class);
        $question->update(['is_active' => ! $question->is_active]);

        return back()->with('flash', [
            'type' => 'success',
            'message' => 'Estado de la pregunta actualizado.',
        ]);
    }

    /**
     * Actualizar pregunta existente.
     */
    public function update(Request $request, string $roomId, string $questionId)
    {
        $question = TriviaQuestion::findOrFail($questionId);
        $this->authorize('update', $question);

        $validated = $request->validate([
            'question_text' => 'required|string|max:1000',
            'options' => 'required|array|min:2|max:4',
            'options.*' => 'required|string|max:500',
            'correct_option_index' => 'required|integer|min:0|max:3',
            'time_limit_seconds' => 'required|integer|min:5|max:120',
            'points' => 'nullable|integer|min:1|max:1000', // sin efecto en el puntaje (lo fija TriviaAnswerScorer): ya no se pide
            'category' => 'nullable|string|max:50',
            'difficulty' => 'required|in:easy,medium,hard',
            'explanation' => 'nullable|string|max:2000',
            'image_url' => 'nullable|url|max:500',
            'is_active' => 'boolean',
        ]);

        if ($errors = $this->integrityErrors($validated, (string) $question->id)) {
            return back()->withErrors($errors)->withInput();
        }

        try {
            $question->update([
                'question_text' => $validated['question_text'],
                'options' => array_values($validated['options']),
                'correct_option_index' => $validated['correct_option_index'],
                'time_limit_seconds' => $validated['time_limit_seconds'],
                'points' => $validated['points'] ?? $question->points ?? 100,
                'category' => $validated['category'] ?? null,
                'difficulty' => $validated['difficulty'],
                'explanation' => $validated['explanation'] ?? null,
                'image_url' => $validated['image_url'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]);

            // Revisada y guardada por un admin: los reportes pendientes de esta pregunta quedan atendidos.
            DB::connection('pgsql_trivia')->table('trivia_question_reports')
                ->where('question_id', $questionId)->whereNull('resolved_at')->update(['resolved_at' => now()]);

            return redirect()
                ->route('trivia-questions.index', $roomId)
                ->with('flash', ['type' => 'success', 'message' => 'Pregunta actualizada correctamente.']);
        } catch (Throwable $e) {
            Log::error('Error al actualizar pregunta de trivia.', [
                'error' => $e->getMessage(),
                'usuario' => Auth::id(),
                'question_id' => $questionId,
            ]);

            return back()
                ->withInput()
                ->with('flash', ['type' => 'error', 'message' => 'Error al actualizar la pregunta.']);
        }
    }

    /**
     * Reglas de integridad al crear o editar una pregunta (índice, opciones repetidas, texto duplicado).
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private function integrityErrors(array $data, ?string $ignoreId = null) : array
    {
        $errors = [];
        if ($problems = TriviaQuestionValidator::problems($data['options'], (int) $data['correct_option_index'])) {
            $errors['options'] = $problems[0];
        }
        if (TriviaQuestionValidator::textExists($data['question_text'], $ignoreId)) {
            $errors['question_text'] = 'Ya existe una pregunta con ese texto en el banco.';
        }

        return $errors;
    }
}
