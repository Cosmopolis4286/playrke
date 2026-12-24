<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Models\StopWordVote;
use Illuminate\Support\Facades\DB;

/**
 * Aprendizaje del diccionario. Una palabra desconocida se registra como `pending`;
 * los jugadores que la vieron la votan y, con votos suficientes, queda `approved`
 * o `rejected` para las siguientes partidas. Un admin puede decidir en cualquier momento.
 * Los votos no tocan los puntos de rondas ya cerradas.
 */
final class StopWordModerationService
{
    public const VOTE_APPROVE = 'approve';
    public const VOTE_REJECT = 'reject';

    /** Decisión de un administrador: aprueba o rechaza sin importar los votos. */
    public function moderate(string $wordId, string $status) : StopWord
    {
        $word = StopWord::query()->findOrFail($wordId);
        $word->update(['status' => $status]);

        return $word;
    }

    /** Registra una palabra desconocida (idempotente). Devuelve el id de la palabra. */
    public function registerUnknown(string $locale, string $categoryId, string $normalized) : string
    {
        $word = StopWord::query()->firstOrCreate(
            ['category_id' => $categoryId, 'locale' => $locale, 'word' => $normalized],
            ['letter' => StopWordNormalizer::firstLetter($normalized), 'status' => 'pending'],
        );

        return (string) $word->id;
    }

    /** @return array{status: string, approvals: int, rejections: int} */
    public function vote(string $wordId, string $userId, string $vote) : array
    {
        return DB::transaction(function() use ($wordId, $userId, $vote) : array {
            $word = StopWord::query()->lockForUpdate()->findOrFail($wordId);

            if ($word->status !== 'pending') {
                throw StopException::wordNotPending();
            }
            if (! $this->canVote($word, $userId)) {
                throw StopException::cannotVote();
            }

            StopWordVote::query()->updateOrCreate(['word_id' => $word->id, 'user_id' => $userId], ['vote' => $vote]);

            $word->approvals_count = StopWordVote::query()->where(['word_id' => $word->id, 'vote' => self::VOTE_APPROVE])->count();
            $word->rejections_count = StopWordVote::query()->where(['word_id' => $word->id, 'vote' => self::VOTE_REJECT])->count();

            $needed = max(1, (int) config('stop.moderation.votes_to_decide'));
            if ($word->approvals_count >= $needed && $word->rejections_count * 2 <= $word->approvals_count) {
                $word->status = 'approved';
            } elseif ($word->rejections_count >= $needed && $word->approvals_count * 2 <= $word->rejections_count) {
                $word->status = 'rejected';
            }
            $word->save();

            return ['status' => $word->status, 'approvals' => $word->approvals_count, 'rejections' => $word->rejections_count];
        });
    }

    /**
     * Vota quien jugó una ronda ya cerrada donde otro jugador escribió esa palabra en esa categoría.
     */
    private function canVote(StopWord $word, string $userId) : bool
    {
        $answers = StopAnswer::query()
            ->where('category_id', $word->category_id)
            ->where('normalized', $word->word)
            ->where('user_id', '!=', $userId)
            ->whereIn('round_id', StopRound::query()->where('status', StopRoundStatus::CLOSED->value)->select('id'))
            ->get(['round_id']);

        foreach ($answers as $answer) {
            $gameId = StopRound::query()->whereKey($answer->round_id)->value('game_id');
            if (StopPlayer::query()->where(['game_id' => $gameId, 'user_id' => $userId])->exists()) {
                return true;
            }
        }

        return false;
    }
}
