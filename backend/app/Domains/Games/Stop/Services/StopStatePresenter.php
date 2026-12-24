<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopAnswerReport;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Models\StopWordVote;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * Datos de Stop para el cliente (HTTP y tiempo real). Regla de privacidad:
 * mientras la ronda no cierra, un jugador solo ve sus propias respuestas; la
 * revisión con las de todos sale únicamente con la ronda cerrada.
 */
final class StopStatePresenter
{
    /**
     * Revisión de una ronda cerrada: respuestas de todos con su resultado y puntos.
     *
     * @param array<string, int> $roundTotals
     *
     * @return array<string, mixed>
     */
    public function reveal(StopRound $round, array $roundTotals, ?string $stopperId, int $stopAdjustment, ?string $viewerId = null) : array
    {
        $names = $this->playerNames((string) $round->game_id);
        // La traducción al español acompaña a las palabras en inglés; en salas en español no aplica.
        $locale = $this->roomLocale($round);
        $translations = $locale === 'en' ? $this->translations($round) : [];
        $pending = $this->pendingWordIds($round, $locale);
        $answers = StopAnswer::query()->where('round_id', $round->id)->get();
        $reported = array_flip(app(StopAnswerReportService::class)->hiddenAnswerIds($answers->pluck('id')->map(fn ($id) => (string) $id)->all()));

        return [
            'round' => $this->round($round),
            'stopper_id' => $stopperId,
            'stop_adjustment' => $stopAdjustment,
            'round_totals' => $roundTotals,
            'standings' => $this->standings((string) $round->game_id),
            'answers' => $answers->map(fn (StopAnswer $a) => [
                'id' => (string) $a->id,
                'user_id' => (string) $a->user_id,
                'user_name' => $names[(string) $a->user_id] ?? 'Jugador',
                'category_id' => (string) $a->category_id,
                'text' => $this->visibleText($a, $viewerId, isset($reported[(string) $a->id])),
                'word_id' => in_array($a->reason, ['unknown_word', 'unknown_word_consensus'], true) ? ($pending[$a->category_id . '|' . $a->normalized] ?? null) : null,
                'translation_es' => $translations[$a->category_id . '|' . $a->normalized] ?? null,
                'status' => $a->status,
                'points' => $a->points,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function round(StopRound $round) : array
    {
        $spanish = $this->roomLocale($round) === 'es';
        $cats = StopCategory::query()->whereIn('id', $round->category_ids)->get(['id', 'name', 'name_es'])->keyBy('id');

        return [
            'id' => (string) $round->id,
            'number' => $round->number,
            'letter' => $round->letter,
            'status' => $round->status,
            'categories' => array_map(fn ($id) => ['id' => (string) $id, 'name' => ($spanish ? ($cats[$id]->name_es ?? null) : null) ?? $cats[$id]->name ?? '', 'name_es' => $cats[$id]->name_es ?? null], $round->category_ids),
            'started_at_ms' => $this->ms($round->started_at),
            'stop_allowed_at_ms' => $this->ms($round->started_at->copy()->addSeconds((int) config('stop.min_seconds_before_stop'))),
            'ends_at_ms' => $this->ms($round->ends_at),
            'grace_ends_at_ms' => $round->grace_ends_at ? $this->ms($round->grace_ends_at) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function snapshot(StopGame $game, string $userId, CarbonInterface $now) : array
    {
        $round = StopRound::query()->where('game_id', $game->id)->orderByDesc('number')->first();

        $room = StopRoom::query()->find($game->room_id);
        $isHost = $room && (string) $room->host_id === $userId;

        $snapshot = [
            // El código solo lo ve el anfitrión: es lo que comparte para invitar a una sala privada.
            'room' => $room ? ['title' => $room->title, 'locale' => $room->locale, 'visibility' => $room->visibility, 'is_host' => $isHost, 'code' => $isHost ? $room->code : null] : null,
            'game' => ['id' => (string) $game->id, 'status' => $game->status, 'current_round' => $game->current_round, 'rematch_game_id' => $game->status === StopGameStatus::FINISHED->value ? $game->openRematchId() : null],
            'standings' => $this->standings((string) $game->id),
            'server_now_ms' => $this->ms($now),
            'round' => $round ? $this->round($round) : null,
            'my_answers' => (object) [],
            'my_votes' => (object) [],
            'my_reports' => [],
            'reveal' => null,
        ];

        if ($round) {
            $snapshot['my_answers'] = (object) StopAnswer::query()
                ->where(['round_id' => $round->id, 'user_id' => $userId])->pluck('raw', 'category_id')->all();

            if ($round->status === StopRoundStatus::CLOSED->value) {
                // Solo los votos sobre las palabras de esta revisión (no todo el historial del jugador).
                $wordIds = array_values($this->pendingWordIds($round, $this->roomLocale($round)));
                $snapshot['my_votes'] = (object) ($wordIds === [] ? [] : StopWordVote::query()
                    ->where('user_id', $userId)->whereIn('word_id', $wordIds)->pluck('vote', 'word_id')->all());

                $totals = StopAnswer::query()->where('round_id', $round->id)->selectRaw('user_id, SUM(points) as pts')->groupBy('user_id')->pluck('pts', 'user_id')
                    ->map(fn ($v) => (int) $v)->all();
                if ($round->stopped_by_user_id) {
                    $stopper = (string) $round->stopped_by_user_id;
                    $totals[$stopper] = ($totals[$stopper] ?? 0) + (int) $round->stop_adjustment;
                }
                // Respuestas de esta revisión que ya reporté (para no ofrecer el botón otra vez).
                $snapshot['my_reports'] = StopAnswerReport::query()->where(['round_id' => $round->id, 'reporter_id' => $userId])->pluck('answer_id')->map(fn ($id) => (string) $id)->all();
                $snapshot['reveal'] = $this->reveal($round, $totals, $round->stopped_by_user_id ? (string) $round->stopped_by_user_id : null, (int) $round->stop_adjustment, $userId);
            }
        }

        return $snapshot;
    }

    /** @return list<array{user_id: string, name: string, total_score: int, position: ?int}> */
    public function standings(string $gameId) : array
    {
        $names = $this->playerNames($gameId);

        return StopPlayer::query()->where('game_id', $gameId)->orderByDesc('total_score')->get()
            ->map(fn (StopPlayer $p) => [
                'user_id' => (string) $p->user_id,
                'name' => $names[(string) $p->user_id] ?? 'Jugador',
                'total_score' => $p->total_score,
                'position' => $p->position,
                'left' => $p->left_at !== null,
            ])->all();
    }

    private function ms(CarbonInterface $time) : int
    {
        return (int) round($time->getPreciseTimestamp(3));
    }

    /**
     * Palabras de la ronda que siguen pendientes de votación.
     *
     * @return array<string, string> clave "categoryId|palabraNormalizada" → id de la palabra
     */
    private function pendingWordIds(StopRound $round, string $locale) : array
    {
        $normalized = StopAnswer::query()->where('round_id', $round->id)->pluck('normalized')->unique()->all();

        return StopWord::query()->where(['locale' => $locale, 'status' => 'pending'])
            ->whereIn('category_id', $round->category_ids)->whereIn('word', $normalized)->get()
            ->mapWithKeys(fn (StopWord $w) => [$w->category_id . '|' . $w->word => (string) $w->id])->all();
    }

    /** @return array<string, string> */
    private function playerNames(string $gameId) : array
    {
        $ids = StopPlayer::query()->where('game_id', $gameId)->pluck('user_id')->all();

        return User::query()->whereIn('id', $ids)->get()->mapWithKeys(fn (User $u) => [
            (string) $u->id => StopDisplayName::for($u),
        ])->all();
    }

    private function roomLocale(StopRound $round) : string
    {
        return (string) StopRoom::query()
            ->whereIn('id', StopGame::query()->where('id', $round->game_id)->select('room_id'))
            ->value('locale') ?: 'en';
    }

    /**
     * Traducción al español de las palabras del diccionario usadas en la ronda.
     *
     * @return array<string, ?string> clave "categoryId|palabraNormalizada"
     */
    private function translations(StopRound $round) : array
    {
        $normalized = StopAnswer::query()->where('round_id', $round->id)->pluck('normalized')->unique()->all();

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
