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
use App\Models\User;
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
            $eligible = $this->eligibleVoters($word, $userId);
            if ($eligible === null) {
                throw StopException::cannotVote();
            }
            $this->assertTrustedVoter($word, $userId);

            StopWordVote::query()->updateOrCreate(['word_id' => $word->id, 'user_id' => $userId], ['vote' => $vote]);

            $word->approvals_count = StopWordVote::query()->where(['word_id' => $word->id, 'vote' => self::VOTE_APPROVE])->count();
            $word->rejections_count = StopWordVote::query()->where(['word_id' => $word->id, 'vote' => self::VOTE_REJECT])->count();

            // Sala pequeña: no se exige más de los votantes posibles, pero nunca menos de 2 votos.
            $needed = max(2, min((int) config('stop.moderation.votes_to_decide'), $eligible));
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
     * Cuenta joven o con demasiados votos hoy: no vota (defensa básica contra cuentas múltiples).
     * Cambiar un voto ya emitido no consume cupo.
     */
    private function assertTrustedVoter(StopWord $word, string $userId) : void
    {
        $user = User::query()->find($userId);
        $minHours = (int) config('stop.moderation.min_account_age_hours');
        if (! $user || ($minHours > 0 && $user->created_at?->gt(now()->subHours($minHours)))) {
            throw StopException::accountTooNew();
        }

        $isChange = StopWordVote::query()->where(['word_id' => $word->id, 'user_id' => $userId])->exists();
        $today = StopWordVote::query()->where('user_id', $userId)->where('created_at', '>=', now()->subDay())->count();
        if (! $isChange && $today >= (int) config('stop.moderation.max_votes_per_day')) {
            throw StopException::voteLimitReached();
        }
    }

    /**
     * Votantes posibles de la mejor partida donde apareció la palabra, o null si este usuario
     * no puede votar. Vota quien jugó una ronda ya cerrada donde otro escribió la palabra y
     * nunca quien la escribió alguna vez (ni en otra partida): así un autor no puede aprobar lo suyo.
     */
    private function eligibleVoters(StopWord $word, string $userId) : ?int
    {
        $answers = StopAnswer::query()
            ->where('category_id', $word->category_id)
            ->where('normalized', $word->word)
            ->whereIn('round_id', StopRound::query()->where('status', StopRoundStatus::CLOSED->value)->select('id'))
            ->get(['round_id', 'user_id']);

        $authors = $answers->pluck('user_id')->map(fn ($id) => (string) $id)->unique();
        if ($authors->contains($userId)) {
            return null;
        }

        $best = null;
        foreach ($answers->pluck('round_id')->unique() as $roundId) {
            $gameId = StopRound::query()->whereKey($roundId)->value('game_id');
            $players = StopPlayer::query()->where('game_id', $gameId)->pluck('user_id')->map(fn ($id) => (string) $id);
            if ($players->contains($userId)) {
                $best = max($best ?? 0, $players->diff($authors)->count());
            }
        }

        return $best;
    }
}
