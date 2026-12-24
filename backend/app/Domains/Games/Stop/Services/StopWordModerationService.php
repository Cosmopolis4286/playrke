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
use Illuminate\Support\Facades\Log;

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

    /** Partidas más recientes del votante que se miran para saber cuántos votantes posibles hay. */
    private const VOTER_GAMES_SCANNED = 20;

    /** Solo letras, espacios y guion; 2 a 40 caracteres y hasta 3 palabras (sin números ni direcciones). */
    public static function looksLikeAWord(string $normalized) : bool
    {
        return mb_strlen($normalized, 'UTF-8') >= 2 && mb_strlen($normalized, 'UTF-8') <= 40
            && preg_match('/^[a-zñ]+(?:[ -][a-zñ]+){0,2}$/u', $normalized) === 1;
    }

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

    /**
     * Registra las palabras desconocidas de una ronda como pendientes de voto, con topes:
     * solo palabras con forma de palabra (letras, hasta 3 palabras), un máximo de nuevas por
     * ronda y un máximo de pendientes por idioma. Lo que no entra a la cola no pierde nada:
     * su respuesta ya quedó en revisión sin puntos.
     *
     * @param list<array{category_id: string, normalized: string}> $items
     *
     * @return int palabras nuevas registradas
     */
    public function registerUnknownBatch(string $locale, array $items) : int
    {
        $unique = [];
        foreach ($items as $item) {
            if (self::looksLikeAWord($item['normalized'])) {
                $unique[$item['category_id'] . '|' . $item['normalized']] = $item;
            }
        }
        if ($unique === []) {
            return 0;
        }

        $existing = StopWord::query()->where('locale', $locale)
            ->whereIn('category_id', array_column($unique, 'category_id'))->whereIn('word', array_column($unique, 'normalized'))
            ->get(['category_id', 'word'])->map(fn (StopWord $w) => $w->category_id . '|' . $w->word)->all();
        $new = array_values(array_diff_key($unique, array_flip($existing)));

        $room = max(0, (int) config('stop.moderation.max_new_words_per_round'));
        $left = max(0, (int) config('stop.moderation.max_pending_words') - StopWord::query()->where(['locale' => $locale, 'status' => 'pending'])->count());
        $budget = min($room, $left, count($new));

        foreach (array_slice($new, 0, $budget) as $item) {
            $this->registerUnknown($locale, $item['category_id'], $item['normalized']);
        }
        if ($budget < count($new)) {
            Log::info('[Stop] palabras nuevas sin registrar por tope: ' . (count($new) - $budget), ['locale' => $locale]);
        }

        return $budget;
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
            ->whereIn('round_id', StopRound::query()->where('status', StopRoundStatus::CLOSED->value)->select('id'));

        // Solo se trae lo necesario (autores distintos y partidas distintas), no cada respuesta histórica de la palabra:
        // una palabra muy usada acumula miles. El diccionario crece sin que esto se encarezca.
        $authors = (clone $answers)->distinct()->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        if (in_array($userId, $authors, true)) {
            return null;
        }

        $games = StopRound::query()->whereIn('id', (clone $answers)->select('round_id'))->select('game_id');
        $mine = StopPlayer::query()->where('user_id', $userId)->whereIn('game_id', $games)->orderByDesc('game_id')->limit(self::VOTER_GAMES_SCANNED)->pluck('game_id');

        $best = null;
        foreach ($mine as $gameId) {
            $others = StopPlayer::query()->where('game_id', $gameId)->whereNotIn('user_id', $authors)->count();
            $best = max($best ?? 0, $others);
        }

        return $best;
    }
}
