<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopAnswerReport;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Models\StopWordVote;
use App\Support\ShortCache;
use Illuminate\Support\Facades\Cache;

/**
 * Revisión de una ronda cerrada de Stop para el cliente. Regla de privacidad: la revisión con las respuestas de todos sale
 * únicamente con la ronda cerrada; las ajenas van enmascaradas según las reglas y cada jugador recupera el texto de las suyas.
 */
final class StopRevealPresenter
{
    /** Olvida la revisión en caché de una ronda (p. ej. al ocultarse una respuesta por reportes). */
    public static function forgetReveal(StopRound $round) : void
    {
        Cache::forget(self::revealCacheKey($round));
    }

    private static function revealCacheKey(StopRound $round) : string
    {
        return 'stop:reveal:' . $round->id . ':' . ($round->closed_at?->getTimestamp() ?? 0);
    }

    public function __construct(private readonly StopRoundPresenter $rounds)
    {
    }

    /**
     * Lo propio de un jugador sobre una ronda cerrada (sus respuestas, votos y reportes) más la revisión común.
     *
     * Lo común a todos los jugadores se arma una vez y se comparte unos segundos (cada jugador pedía la suya al recibir el
     * cierre: ~12 consultas × hasta 50 jugadores). Solo lo propio se consulta por jugador.
     *
     * @param list<array<string, mixed>> $standings
     *
     * @return array{my_answers: object, my_votes: object, my_reports: list<string>, reveal: array<string, mixed>}
     */
    public function forViewer(StopRound $round, ?StopRoom $room, string $locale, array $standings, string $userId) : array
    {
        $common = ShortCache::remember(
            self::revealCacheKey($round),
            (int) config('stop.reveal_cache_seconds', 2),
            fn () => $this->commonFor($round, $room, $locale, $standings),
        );

        // Solo los votos sobre las palabras de esta revisión (no todo el historial del jugador).
        $wordIds = array_values($common['pending']);
        // El texto de mis propias respuestas siempre se ve; las ajenas ya vienen enmascaradas según las reglas.
        $reveal = $common['reveal'];
        $reveal['answers'] = array_map(
            fn (array $a) => $a['user_id'] === $userId ? array_merge($a, ['text' => $common['raw'][$a['id']] ?? $a['text']]) : $a,
            $reveal['answers'],
        );

        return [
            'my_answers' => (object) ($common['mine'][$userId] ?? []),
            'my_votes' => (object) ($wordIds === [] ? [] : StopWordVote::query()
                ->where('user_id', $userId)->whereIn('word_id', $wordIds)->pluck('vote', 'word_id')->all()),
            // Respuestas de esta revisión que ya reporté (para no ofrecer el botón otra vez).
            'my_reports' => StopAnswerReport::query()->where(['round_id' => $round->id, 'reporter_id' => $userId])->pluck('answer_id')->map(fn ($id) => (string) $id)->all(),
            'reveal' => $reveal,
        ];
    }

    /**
     * Revisión de una ronda cerrada: respuestas de todos con su resultado y puntos.
     *
     * Los datos opcionales (clasificación, idioma, respuestas, palabras pendientes) los pasa `snapshot()` ya leídos para no
     * repetir consultas; si faltan, se leen aquí.
     *
     * @param array<string, int>                               $roundTotals
     * @param list<array<string, mixed>>                       $standings
     * @param ?\Illuminate\Support\Collection<int, StopAnswer> $answers
     * @param ?array<string, string>                           $pending
     *
     * @return array<string, mixed>
     */
    public function reveal(StopRound $round, array $roundTotals, ?string $stopperId, int $stopAdjustment, ?string $viewerId, array $standings, ?StopRoom $room = null, $answers = null, ?array $pending = null) : array
    {
        $names = array_column($standings, 'name', 'user_id');
        // La traducción al español acompaña a las palabras en inglés; en salas en español no aplica.
        $room ??= StopRoom::query()->whereIn('id', StopGame::query()->where('id', $round->game_id)->select('room_id'))->first();
        $locale = $room ? ((string) $room->locale ?: 'en') : 'en';
        $answers ??= StopAnswer::query()->where('round_id', $round->id)->get();
        $normalized = $answers->pluck('normalized')->unique()->values()->all();
        $translations = $locale === 'en' ? $this->translations($round, $normalized) : [];
        $pending ??= $this->pendingWordIds($round, $locale, $normalized);
        $reported = array_flip(app(StopAnswerReportService::class)->hiddenAnswerIds($answers->pluck('id')->map(fn ($id) => (string) $id)->all()));

        return [
            'round' => $this->rounds->round($round, $locale),
            'stopper_id' => $stopperId,
            'stop_adjustment' => $stopAdjustment,
            // Cuándo termina la revisión (crece con los jugadores) y si tras ella viene el resultado final, para la cuenta atrás.
            'next_round_at_ms' => $round->closed_at ? $this->rounds->ms($round->closed_at->copy()->addSeconds(StopRevealTiming::seconds(count($standings)))) : null,
            'is_last_round' => $room ? $round->number >= (int) $room->rounds_count : false,
            'round_totals' => $roundTotals,
            'standings' => $standings,
            'answers' => $answers->map(fn (StopAnswer $a) => [
                'id' => (string) $a->id,
                'user_id' => (string) $a->user_id,
                'user_name' => $names[(string) $a->user_id] ?? 'Jugador',
                'category_id' => (string) $a->category_id,
                'text' => $this->visibleText($a, $viewerId, isset($reported[(string) $a->id])),
                'word_id' => in_array($a->reason, ['unknown_word', 'unknown_word_consensus'], true) ? ($pending[$a->category_id . '|' . $a->normalized] ?? null) : null,
                'translation_es' => $translations[$a->category_id . '|' . $a->normalized] ?? null,
                'status' => $a->status,
                // Motivo de una respuesta inválida o en revisión (el cliente lo traduce); sirve de explicación, no cambia puntos.
                'reason' => $a->reason,
                'points' => $a->points,
            ])->all(),
        ];
    }

    /**
     * Revisión de una ronda cerrada sin nada propio de un jugador: totales, palabras pendientes, la revisión con las
     * respuestas ajenas ya enmascaradas, y el texto original de cada respuesta para devolver a su autor lo suyo.
     *
     * @param list<array<string, mixed>> $standings
     *
     * @return array{pending: array<string, string>, reveal: array<string, mixed>, raw: array<string, string>, mine: array<string, array<string, string>>}
     */
    private function commonFor(StopRound $round, ?StopRoom $room, string $locale, array $standings) : array
    {
        // Una sola lectura de las respuestas de la ronda para mis respuestas, los totales y la revisión.
        $answers = StopAnswer::query()->where('round_id', $round->id)->get();
        $pending = $this->pendingWordIds($round, $locale, $answers->pluck('normalized')->unique()->values()->all());

        $totals = [];
        foreach ($answers as $answer) {
            $totals[(string) $answer->user_id] = ($totals[(string) $answer->user_id] ?? 0) + (int) $answer->points;
        }
        if ($round->stopped_by_user_id) {
            $stopper = (string) $round->stopped_by_user_id;
            $totals[$stopper] = ($totals[$stopper] ?? 0) + (int) $round->stop_adjustment;
        }

        $mine = [];
        foreach ($answers as $answer) {
            $mine[(string) $answer->user_id][(string) $answer->category_id] = $answer->raw;
        }

        return [
            'pending' => $pending,
            'reveal' => $this->reveal(
                $round,
                $totals,
                $round->stopped_by_user_id ? (string) $round->stopped_by_user_id : null,
                (int) $round->stop_adjustment,
                null,
                $standings,
                $room,
                $answers,
                $pending,
            ),
            'raw' => $answers->mapWithKeys(fn (StopAnswer $a) => [(string) $a->id => $a->raw])->all(),
            'mine' => $mine,
        ];
    }

    /**
     * Palabras de la ronda que siguen pendientes de votación.
     *
     * @param list<string> $normalized palabras normalizadas escritas en la ronda
     *
     * @return array<string, string> clave "categoryId|palabraNormalizada" → id de la palabra
     */
    private function pendingWordIds(StopRound $round, string $locale, array $normalized) : array
    {
        if ($normalized === []) {
            return [];
        }

        return StopWord::query()->where(['locale' => $locale, 'status' => 'pending'])
            ->whereIn('category_id', $round->category_ids)->whereIn('word', $normalized)->get()
            ->mapWithKeys(fn (StopWord $w) => [$w->category_id . '|' . $w->word => (string) $w->id])->all();
    }

    /**
     * Traducción al español de las palabras del diccionario usadas en la ronda.
     *
     * @return array<string, ?string> clave "categoryId|palabraNormalizada"
     */
    private function translations(StopRound $round, array $normalized) : array
    {
        if ($normalized === []) {
            return [];
        }

        return StopWord::query()->where('locale', 'en')->whereIn('category_id', $round->category_ids)->whereIn('word', $normalized)
            ->whereNotNull('translation_es')->get()
            ->mapWithKeys(fn (StopWord $w) => [$w->category_id . '|' . $w->word => $w->translation_es])->all();
    }

    /**
     * Lo que se enseña de una respuesta en la revisión. Su autor siempre ve la suya; los demás no ven una palabra
     * prohibida, ni una reportada por varios jugadores, ni un texto desconocido que no parece una palabra (números, enlaces, frases): ahí cabe cualquier cosa.
     */
    private function visibleText(StopAnswer $a, ?string $viewerId, bool $reported = false) : string
    {
        if ($viewerId !== null && (string) $a->user_id === $viewerId) {
            return $a->raw;
        }

        $hidden = $reported || $a->reason === StopAnswerValidator::REASON_BLOCKED_WORD
            || ($a->status === StopAnswerStatus::PENDING_REVIEW->value && ! StopWordModerationService::looksLikeAWord($a->normalized));

        return $hidden ? '•••' : $a->raw;
    }
}
