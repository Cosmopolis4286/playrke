<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\ValueObjects\StopScoringRules;
use App\Support\ShortCache;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Motor de una ronda de Stop, con el servidor como única autoridad del tiempo y
 * del orden. Toda mutación de la ronda toma el bloqueo de su fila
 * (`lockForUpdate`), así que dos ¡STOP! casi simultáneos tienen un único ganador
 * y una respuesta tardía no se cuela durante el cierre. `$now` se inyecta para
 * poder probar el reloj.
 */
final class StopRoundService
{
    public function __construct(
        private readonly StopLetterPicker $letters,
        private readonly StopAnswerValidator $validator,
        private readonly StopWordModerationService $moderation,
        private readonly StopRoundScorer $scorer,
    ) {
    }

    /**
     * Valida y puntúa la ronda una vez vencido su plazo (reloj o margen tras
     * STOP). Idempotente: una segunda llamada devuelve el mismo resumen.
     *
     * @return array{round_id: string, totals: array<string, int>, stopper_id: ?string, stop_adjustment: int, already_closed: bool}
     */
    public function closeRound(string $roundId, ?CarbonInterface $now = null) : array
    {
        $now ??= now();

        return DB::transaction(function() use ($roundId, $now) : array {
            $round = StopRound::query()->lockForUpdate()->findOrFail($roundId);

            if ($round->status === StopRoundStatus::CLOSED->value) {
                return $this->summary($round);
            }

            $deadline = $round->status === StopRoundStatus::STOPPED->value ? $round->grace_ends_at : $round->ends_at;
            if ($now->lt($deadline)) {
                throw StopException::notYetClosable();
            }

            $game = StopGame::query()->findOrFail($round->game_id);
            $room = StopRoom::query()->findOrFail($game->room_id);
            $playerIds = StopPlayer::query()->where('game_id', $game->id)->pluck('user_id')->map(fn ($id) => (string) $id)->all();

            $answers = StopAnswer::query()->where('round_id', $round->id)->get()->values();
            $checked = [];
            $results = $this->validator->validateMany(
                $round->letter,
                $answers->map(fn (StopAnswer $a) => ['category_id' => (string) $a->category_id, 'normalized' => $a->normalized])->all(),
                $room->locale,
            );
            foreach ($answers as $index => $answer) {
                $result = $results[$index];
                $checked[$index] = [
                    'user_id' => (string) $answer->user_id,
                    'category_id' => (string) $answer->category_id,
                    // Un plural aprobado puntúa como su singular: «gato» y «gatos» son la misma palabra (compartida).
                    'normalized' => $result['canonical'] ?? $answer->normalized,
                    'valid' => $result['status'] === StopAnswerStatus::VALID,
                    'result' => $result,
                ];
            }

            $checked = $this->applyUnknownConsensus($checked);

            // Palabras fuera del diccionario (también las aceptadas por consenso): quedan pendientes para que los jugadores las voten.
            $this->moderation->registerUnknownBatch($room->locale, array_values(array_map(
                fn (array $c) => ['category_id' => $c['category_id'], 'normalized' => $c['normalized']],
                array_filter($checked, fn (array $c) => in_array($c['result']['reason'], [StopAnswerValidator::REASON_UNKNOWN_WORD, StopAnswerValidator::REASON_UNKNOWN_CONSENSUS], true)),
            )));

            $stopper = $round->stopped_by_user_id ? (string) $round->stopped_by_user_id : null;
            $scored = $this->scorer->score(
                array_map(fn (array $c) => collect($c)->except('result')->all() + ['pending' => $c['result']['status'] === StopAnswerStatus::PENDING_REVIEW], $checked),
                array_map('strval', $round->category_ids),
                $playerIds,
                StopScoringRules::fromConfig($room->scoring),
                $stopper,
            );

            // Por lotes: una sala llena son cientos de respuestas, pero pocas combinaciones distintas de estado, motivo y
            // puntos. Un UPDATE por combinación en vez de uno por respuesta, con la fila de la ronda bloqueada todo el rato.
            $groups = [];
            foreach ($answers as $index => $answer) {
                $key = $checked[$index]['result']['status']->value . '|' . ($checked[$index]['result']['reason'] ?? '') . '|' . $scored['answers'][$index];
                $groups[$key]['ids'][] = $answer->id;
                $groups[$key]['values'] = [
                    'status' => $checked[$index]['result']['status']->value,
                    'reason' => $checked[$index]['result']['reason'],
                    'points' => $scored['answers'][$index],
                ];
            }
            foreach ($groups as $group) {
                StopAnswer::query()->whereIn('id', $group['ids'])->update($group['values']);
            }

            $this->addScores((string) $game->id, $scored['totals']);

            $round->update([
                'status' => StopRoundStatus::CLOSED->value,
                'closed_at' => $now,
                'stop_adjustment' => $scored['stop_adjustment'],
            ]);

            return ['round_id' => (string) $round->id, 'totals' => $scored['totals'], 'stopper_id' => $stopper, 'stop_adjustment' => $scored['stop_adjustment'], 'already_closed' => false];
        });
    }

    /** ¡STOP!: solo con todas las categorías llenas y solo el primero (orden estricto por bloqueo). */
    public function pressStop(string $roundId, string $userId, ?CarbonInterface $now = null) : StopRound
    {
        $now ??= now();

        return DB::transaction(function() use ($roundId, $userId, $now) : StopRound {
            $round = StopRound::query()->lockForUpdate()->findOrFail($roundId);
            $this->assertPlayer($round, $userId);

            if ($round->status === StopRoundStatus::STOPPED->value) {
                throw StopException::alreadyStopped();
            }
            if ($round->status !== StopRoundStatus::OPEN->value || ! $this->isAccepting($round, $now)) {
                throw StopException::roundNotAccepting();
            }

            $min = (int) config('stop.min_seconds_before_stop');
            if ($now->lt($round->started_at->copy()->addSeconds($min))) {
                throw StopException::stopTooEarly($min);
            }

            $mine = StopAnswer::query()->where('round_id', $round->id)->where('user_id', $userId)->get(['category_id', 'normalized']);
            if ($mine->count() < count($round->category_ids)) {
                throw StopException::incompleteAnswers();
            }

            $room = StopRoom::query()->whereKey(StopGame::query()->whereKey($round->game_id)->value('room_id'))->first(['locale', 'grace_seconds']);
            $grace = (int) ($room?->grace_seconds ?? 0);

            // Contra quien rellena basura para cortar la ronda a los demás: ninguna respuesta puede ser ya inválida de
            // forma segura (otra letra, o palabra rechazada por el diccionario). Las desconocidas sí valen: el diccionario es corto.
            $checks = $this->validator->validateMany(
                $round->letter,
                $mine->map(fn (StopAnswer $a) => ['category_id' => (string) $a->category_id, 'normalized' => $a->normalized])->all(),
                $room?->locale,
            );
            foreach ($checks as $check) {
                if ($check['status'] === StopAnswerStatus::INVALID) {
                    throw StopException::invalidAnswers();
                }
            }

            $round->update([
                'status' => StopRoundStatus::STOPPED->value,
                'stopped_by_user_id' => $userId,
                'stopped_at' => $now,
                'grace_ends_at' => $now->copy()->addSeconds($grace),
            ]);

            return $round->refresh();
        });
    }

    /**
     * Guarda (o corrige) la respuesta de un jugador. Un texto vacío borra la
     * respuesta. Idempotente: repetir el mismo texto no cambia nada.
     */
    public function saveAnswer(string $roundId, string $userId, string $categoryId, string $raw, ?CarbonInterface $now = null) : void
    {
        $now ??= now();

        DB::transaction(function() use ($roundId, $userId, $categoryId, $raw, $now) : void {
            // Bloqueo compartido: los jugadores que escriben a la vez no se serializan entre sí, pero siguen esperando a
            // ¡STOP! y al cierre (que toman el bloqueo exclusivo), así que una respuesta tardía no se cuela.
            $round = StopRound::query()->sharedLock()->findOrFail($roundId);
            $this->assertPlayer($round, $userId);

            if (! in_array($categoryId, array_map('strval', $round->category_ids), true)) {
                throw StopException::categoryNotInRound();
            }
            if (! $this->isAccepting($round, $now, $this->latencyGrace())) {
                throw StopException::roundNotAccepting();
            }

            $raw = mb_substr(trim($raw), 0, 80, 'UTF-8');
            $normalized = StopWordNormalizer::normalize($raw);
            if ($normalized === '') {
                // forceDelete: el índice único (ronda, jugador, categoría) no admite borrado lógico
                StopAnswer::withTrashed()->where(['round_id' => $round->id, 'user_id' => $userId, 'category_id' => $categoryId])->forceDelete();

                return;
            }

            StopAnswer::query()->updateOrCreate(
                ['round_id' => $round->id, 'user_id' => $userId, 'category_id' => $categoryId],
                ['raw' => $raw, 'normalized' => $normalized, 'status' => StopAnswerStatus::PENDING->value, 'reason' => null, 'points' => 0],
            );
        });
    }

    public function startRound(StopGame $game, ?CarbonInterface $now = null) : StopRound
    {
        $now ??= now();

        return DB::transaction(function() use ($game, $now) : StopRound {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if ($game->status !== StopGameStatus::PLAYING->value) {
                throw StopException::gameNotPlaying();
            }

            $room = StopRoom::query()->findOrFail($game->room_id);
            $eligible = StopCategory::query()
                ->where('is_active', true)
                ->when(! $room->hard_letters, fn ($q) => $q->where('difficulty', 'normal'))
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all();

            // Si el anfitrión eligió categorías, se juega solo con ellas (las que sigan activas); si ya no alcanzan, se sortea como siempre.
            if (! empty($room->category_ids)) {
                $chosen = array_values(array_intersect($eligible, array_map('strval', $room->category_ids)));
                if (count($chosen) >= $room->categories_per_round) {
                    $eligible = $chosen;
                }
            }

            // Se prefieren las categorías con palabras aprobadas en el idioma de la sala (las de apellido, comida, etc. son solo en
            // español: una sala en inglés no puede puntuar «Apellido»). Si no alcanzan, se usan todas las activas (una categoría
            // creada a mano se sostiene con el consenso de los jugadores).
            $withWords = $this->withWordsIn((string) $room->locale, $eligible);
            if (count($withWords) >= $room->categories_per_round) {
                $eligible = $withWords;
            }

            if (count($eligible) < $room->categories_per_round) {
                throw StopException::notEnoughCategories();
            }

            $used = StopRound::query()->where('game_id', $game->id)->pluck('letter')->all();
            [$letter, $categories] = $this->chooseLetterAndCategories($room, $eligible, $used);
            $startedAt = $now->copy()->addSeconds((int) config('stop.countdown_seconds'));

            $round = StopRound::create([
                'game_id' => $game->id,
                'number' => $game->current_round + 1,
                'letter' => $letter,
                'category_ids' => $categories,
                'status' => StopRoundStatus::OPEN->value,
                'started_at' => $startedAt,
                'ends_at' => $startedAt->copy()->addSeconds($room->round_seconds),
            ]);

            $game->update(['current_round' => $round->number]);

            return $round;
        });
    }

    /**
     * Suma los puntos de la ronda en un solo UPDATE (antes uno por jugador, con la fila de la ronda bloqueada). Los jugadores
     * que no suman nada no se tocan. Los ids y los puntos se castean a entero: no entra texto del usuario en el SQL.
     *
     * @param array<string, int> $totals puntos de la ronda por jugador
     */
    private function addScores(string $gameId, array $totals) : void
    {
        $deltas = array_filter($totals, fn ($points) => (int) $points !== 0);
        if ($deltas === []) {
            return;
        }

        $cases = '';
        foreach ($deltas as $userId => $points) {
            $cases .= ' WHEN ' . (int) $userId . ' THEN ' . (int) $points;
        }

        StopPlayer::query()->where('game_id', $gameId)->whereIn('user_id', array_map('strval', array_keys($deltas)))
            ->update(['total_score' => DB::raw('total_score + CASE user_id' . $cases . ' ELSE 0 END')]);
    }

    /**
     * Una palabra fuera del diccionario que escriben al menos `stop.unknown_word_consensus_min` jugadores distintos en la
     * misma categoría vale en esta ronda: el diccionario es corto y una palabra real no debe quedarse en 0 puntos para todos.
     * Debe tener forma de palabra (letras, hasta 3 palabras). Sigue en la cola de votación para aprenderla.
     *
     * @param array<int, array{user_id: string, category_id: string, normalized: string, valid: bool, result: array{status: StopAnswerStatus, reason: ?string}}> $checked
     *
     * @return array<int, array{user_id: string, category_id: string, normalized: string, valid: bool, result: array{status: StopAnswerStatus, reason: ?string}}>
     */
    private function applyUnknownConsensus(array $checked) : array
    {
        $min = (int) config('stop.unknown_word_consensus_min');
        if ($min < 2) {
            return $checked;
        }

        $writers = [];
        foreach ($checked as $c) {
            if ($c['result']['status'] === StopAnswerStatus::PENDING_REVIEW && $c['result']['reason'] === StopAnswerValidator::REASON_UNKNOWN_WORD
                && StopWordModerationService::looksLikeAWord($c['normalized'])) {
                $writers[$c['category_id'] . '|' . $c['normalized']][$c['user_id']] = true;
            }
        }

        foreach ($checked as $index => $c) {
            if (count($writers[$c['category_id'] . '|' . $c['normalized']] ?? []) >= $min && $c['result']['status'] === StopAnswerStatus::PENDING_REVIEW) {
                $checked[$index]['valid'] = true;
                $checked[$index]['result'] = ['status' => StopAnswerStatus::VALID, 'reason' => StopAnswerValidator::REASON_UNKNOWN_CONSENSUS];
            }
        }

        return $checked;
    }

    private function assertPlayer(StopRound $round, string $userId) : void
    {
        $player = StopPlayer::query()->where(['game_id' => $round->game_id, 'user_id' => $userId])->first(['id', 'left_at']);
        if (! $player) {
            throw StopException::notInGame();
        }

        if ($player->left_at !== null) {
            throw StopException::playerLeft();
        }
    }

    /**
     * Elige letra y categorías juntas: solo cuentan las categorías con suficientes palabras
     * aprobadas para esa letra (`stop.min_words_per_letter`), así ninguna ronda sale imposible.
     * Si el diccionario aún no alcanza para ninguna letra, cae al sorteo libre.
     *
     * @param list<string> $eligible categorías activas
     * @param list<string> $used     letras ya usadas en la partida
     *
     * @return array{0: string, 1: list<string>}
     */
    private function chooseLetterAndCategories(StopRoom $room, array $eligible, array $used) : array
    {
        $candidates = $this->letters->candidates($used, (bool) $room->hard_letters, $room->locale);
        $min = max(1, (int) config('stop.min_words_per_letter'));

        $coverage = $this->letterCoverage((string) $room->locale, $eligible, $min);

        foreach ($candidates as $letter) {
            $playable = $coverage[$letter] ?? [];
            if (count($playable) >= $room->categories_per_round) {
                shuffle($playable);

                return [$letter, array_slice($playable, 0, $room->categories_per_round)];
            }
        }

        shuffle($eligible);

        return [$candidates[0], array_slice($eligible, 0, $room->categories_per_round)];
    }

    /** Las respuestas se aceptan entre el fin de la cuenta regresiva y el vencimiento (o el margen tras STOP). */
    private function isAccepting(StopRound $round, CarbonInterface $now, int $graceMs = 0) : bool
    {
        if ($now->lt($round->started_at)) {
            return false;
        }

        return match ($round->status) {
            StopRoundStatus::OPEN->value => $now->lte($round->ends_at->copy()->addMilliseconds($graceMs)),
            StopRoundStatus::STOPPED->value => $now->lte($round->grace_ends_at->copy()->addMilliseconds($graceMs)),
            default => false,
        };
    }

    /**
     * Tolerancia (ms) para que llegue la última palabra escrita justo al vencer el reloj: la petición sale del móvil antes
     * del plazo pero llega después. Debe quedar por debajo del retraso con el que se programa el cierre (1 s).
     */
    private function latencyGrace() : int
    {
        return max(0, min(900, (int) config('stop.answer_latency_grace_ms')));
    }

    /**
     * Categorías con palabras suficientes para cada letra del idioma. Es un GROUP BY sobre el diccionario aprobado que se
     * hacía en cada inicio de ronda, con la partida bloqueada (188 ms con 120 000 palabras, y crece con la carga masiva);
     * el diccionario casi no cambia, así que se guarda unos minutos (`stop.letters_cache_seconds`; 0 no cachea). Una palabra
     * recién aprobada tarda como mucho ese tiempo en contar para elegir letra.
     *
     * @param list<string> $eligible categorías activas
     *
     * @return array<string, list<string>> letra → categorías jugables
     */
    private function letterCoverage(string $locale, array $eligible, int $min) : array
    {
        $cfg = (array) (config('stop.letters.' . $locale) ?? config('stop.letters.' . config('stop.default_locale')));
        $letters = array_values(array_unique(array_merge((array) ($cfg['classic'] ?? []), (array) ($cfg['hard'] ?? []))));
        sort($eligible);

        return ShortCache::remember(
            'stop:letter-coverage:' . $locale . ':' . $min . ':' . md5(implode(',', $eligible)),
            (int) config('stop.letters_cache_seconds'),
            fn () => StopWord::query()
                ->where('locale', $locale)->where('status', 'approved')
                ->whereIn('letter', $letters)->whereIn('category_id', $eligible)
                ->selectRaw('letter, category_id')->groupBy('letter', 'category_id')->havingRaw('COUNT(*) >= ?', [$min])
                ->get()
                ->groupBy('letter')
                ->map(fn ($rows) => $rows->pluck('category_id')->map(fn ($id) => (string) $id)->all())
                ->all(),
        );
    }

    /** @return array{round_id: string, totals: array<string, int>, stopper_id: ?string, stop_adjustment: int, already_closed: bool} */
    private function summary(StopRound $round) : array
    {
        $totals = StopPlayer::query()->where('game_id', $round->game_id)->pluck('user_id')->mapWithKeys(fn ($id) => [(string) $id => 0])->all();
        foreach (StopAnswer::query()->where('round_id', $round->id)->get(['user_id', 'points']) as $answer) {
            $totals[(string) $answer->user_id] = ($totals[(string) $answer->user_id] ?? 0) + $answer->points;
        }

        $stopper = $round->stopped_by_user_id ? (string) $round->stopped_by_user_id : null;
        if ($stopper !== null) {
            $totals[$stopper] = ($totals[$stopper] ?? 0) + (int) $round->stop_adjustment;
        }

        return ['round_id' => (string) $round->id, 'totals' => $totals, 'stopper_id' => $stopper, 'stop_adjustment' => (int) $round->stop_adjustment, 'already_closed' => true];
    }

    /**
     * @param list<string> $eligible
     *
     * @return list<string> las categorías con alguna palabra aprobada en `$locale` (guardado como la cobertura de letras)
     */
    private function withWordsIn(string $locale, array $eligible) : array
    {
        sort($eligible);
        $withWords = ShortCache::remember(
            'stop:categories-with-words:' . $locale . ':' . md5(implode(',', $eligible)),
            (int) config('stop.letters_cache_seconds'),
            fn () => StopWord::query()->where('locale', $locale)->where('status', 'approved')->whereIn('category_id', $eligible)
                ->distinct()->pluck('category_id')->map(fn ($id) => (string) $id)->all(),
        );

        return array_values(array_intersect($eligible, $withWords));
    }
}
