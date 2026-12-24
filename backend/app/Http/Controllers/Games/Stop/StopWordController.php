<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Stop;

use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopWordModerationService;
use App\Exceptions\Domain\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Votación de jugadores y cola de moderación del diccionario de Stop. */
final class StopWordController extends Controller
{
    public function __construct(private readonly StopWordModerationService $moderation)
    {
    }

    public function moderate(Request $request, string $wordId) : JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])]]);
        $word = $this->moderation->moderate($wordId, $data['status']);

        return response()->json(['success' => true, 'status' => $word->status]);
    }

    /** Cola de moderación: palabras pendientes con sus votos, las más votadas primero. */
    public function queue() : Response
    {
        $categories = StopCategory::query()->pluck('name', 'id');

        return Inertia::render('Games/Stop/Admin/Words', [
            'words' => StopWord::query()->where('status', 'pending')
                ->orderByDesc('approvals_count')->orderByDesc('rejections_count')->orderBy('id')->limit(200)->get()
                ->map(fn (StopWord $w) => [
                    'id' => (string) $w->id,
                    'word' => $w->word,
                    'locale' => $w->locale,
                    'letter' => $w->letter,
                    'category' => $categories[$w->category_id] ?? '',
                    'approvals' => $w->approvals_count,
                    'rejections' => $w->rejections_count,
                ])->values()->all(),
        ]);
    }

    public function vote(Request $request, string $wordId) : JsonResponse
    {
        $data = $request->validate(['vote' => ['required', Rule::in([StopWordModerationService::VOTE_APPROVE, StopWordModerationService::VOTE_REJECT])]]);

        try {
            $result = $this->moderation->vote($wordId, (string) Auth::id(), $data['vote']);
        } catch (DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->httpStatus());
        }

        return response()->json(['success' => true] + $result);
    }
}
