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
use App\Models\GameParticipation;
use App\Models\User;
use App\Models\UserAchievement;
use App\Support\ShortCache;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Datos de Stop para el cliente (HTTP y tiempo real). Regla de privacidad:
 * mientras la ronda no cierra, un jugador solo ve sus propias respuestas; la
 * revisión con las de todos sale únicamente con la ronda cerrada.
 */
final class StopStatePresenter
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

    /**
     * Revisión de una ronda cerrada: respuestas de todos con su resultado y puntos.
     *
     * Los datos opcionales (clasificación, idioma, respuestas, palabras pendientes) los pasa `snapshot()` ya leídos para no
     * repetir consultas; si faltan, se leen aquí.
     *
     * @param array<string, int>                               $roundTotals
     * @param ?list<array<string, mixed>>                      $standings
     * @param ?\Illuminate\Support\Collection<int, StopAnswer> $answers
     * @param ?array<string, string>                           $pending
     *
     * @return array<string, mixed>
     */
    public function reveal(StopRound $round, array $roundTotals, ?string $stopperId, int $stopAdjustment, ?string $viewerId = null, ?array $standings = null, ?StopRoom $room = null, $answers = null, ?array $pending = null) : array
    {
        $standings ??= $this->standings((string) $round->game_id);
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
            'round' => $this->round($round, $locale),
            'stopper_id' => $stopperId,
            'stop_adjustment' => $stopAdjustment,
            // Cuándo termina la revisión (crece con los jugadores) y si tras ella viene el resultado final, para la cuenta atrás.
            'next_round_at_ms' => $round->closed_at ? $this->ms($round->closed_at->copy()->addSeconds(StopRevealTiming::seconds(count($standings)))) : null,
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

    /** @return array<string, mixed> */
    public function round(StopRound $round, ?string $locale = null) : array
    {
        $spanish = ($locale ?? $this->roomLocale($round)) === 'es';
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
        $locale = $room ? ((string) $room->locale ?: 'en') : ($round ? $this->roomLocale($round) : 'en');
        $standings = $this->standings((string) $game->id);

        $snapshot = [
            // El código solo lo ve el anfitrión: es lo que comparte para invitar a una sala privada.
            'room' => $room ? ['title' => $room->title, 'locale' => $room->locale, 'visibility' => $room->visibility, 'practice' => (bool) $room->is_practice, 'is_host' => $isHost, 'code' => $isHost ? $room->code : null] : null,
            'game' => ['id' => (string) $game->id, 'status' => $game->status, 'current_round' => $game->current_round, 'rematch_game_id' => $game->status === StopGameStatus::FINISHED->value ? $game->openRematchId() : null],
            'standings' => $standings,
            'server_now_ms' => $this->ms($now),
            'round' => $round ? $this->round($round, $locale) : null,
            'my_answers' => (object) [],
            'my_votes' => (object) [],
            'my_reports' => [],
            'reveal' => null,
        ];

        // Partida terminada: lo que recibió el jugador (XP y logros de esta partida); null si no hubo recompensa.
        if ($game->status === StopGameStatus::FINISHED->value) {
            $snapshot['my_rewards'] = $this->rewardsFor($game, $userId);
        }

        if ($round && $round->status !== StopRoundStatus::CLOSED->value) {
            $snapshot['my_answers'] = (object) StopAnswer::query()
                ->where(['round_id' => $round->id, 'user_id' => $userId])->pluck('raw', 'category_id')->all();
        }

        if ($round && $round->status === StopRoundStatus::CLOSED->value) {
            // Lo común a todos los jugadores se arma una vez y se comparte unos segundos (cada jugador pedía la suya al
            // recibir el cierre: ~12 consultas × hasta 50 jugadores). Solo lo propio se consulta por jugador.
            $common = ShortCache::remember(
                self::revealCacheKey($round),
                (int) config('stop.reveal_cache_seconds', 2),
                fn () => $this->closedRoundBase($round, $room, $locale, $standings),
            );

            $snapshot['my_answers'] = (object) ($common['mine'][$userId] ?? []);
            // Solo los votos sobre las palabras de esta revisión (no todo el historial del jugador).
            $wordIds = array_values($common['pending']);
            $snapshot['my_votes'] = (object) ($wordIds === [] ? [] : StopWordVote::query()
                ->where('user_id', $userId)->whereIn('word_id', $wordIds)->pluck('vote', 'word_id')->all());
            // Respuestas de esta revisión que ya reporté (para no ofrecer el botón otra vez).
            $snapshot['my_reports'] = StopAnswerReport::query()->where(['round_id' => $round->id, 'reporter_id' => $userId])->pluck('answer_id')->map(fn ($id) => (string) $id)->all();

            // El texto de mis propias respuestas siempre se ve; las ajenas ya vienen enmascaradas según las reglas.
            $reveal = $common['reveal'];
            $reveal['answers'] = array_map(
                fn (array $a) => $a['user_id'] === $userId ? array_merge($a, ['text' => $common['raw'][$a['id']] ?? $a['text']]) : $a,
                $reveal['answers'],
            );
            $snapshot['reveal'] = $reveal;
        }

        return $snapshot;
    }

    /** @return list<array{user_id: string, name: string, total_score: int, position: ?int}> */
    public function standings(string $gameId) : array
    {
        $players = StopPlayer::query()->where('game_id', $gameId)->orderByDesc('total_score')->get();
        $names = $this->namesFor($players->pluck('user_id')->all());

        return $players->map(fn (StopPlayer $p) => [
            'user_id' => (string) $p->user_id,
            'name' => $names[(string) $p->user_id] ?? 'Jugador',
            'total_score' => $p->total_score,
            'position' => $p->position,
            'left' => $p->left_at !== null,
        ])->all();
    }

    /**
     * Revisión de una ronda cerrada sin nada propio de un jugador: totales, palabras pendientes, la revisión con las
     * respuestas ajenas ya enmascaradas, y el texto original de cada respuesta para devolver a su autor lo suyo.
     *
     * @param list<array<string, mixed>> $standings
     *
     * @return array{pending: array<string, string>, reveal: array<string, mixed>, raw: array<string, string>, mine: array<string, array<string, string>>}
     */
    private function closedRoundBase(StopRound $round, ?StopRoom $room, string $locale, array $standings) : array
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

    private function ms(CarbonInterface $time) : int
    {
        return (int) round($time->getPreciseTimestamp(3));
    }

    /**
     * Nombre visible de cada usuario (solo las columnas que hacen falta: no se cargan los datos personales).
     *
     * @param list<int|string> $ids
     *
     * @return array<string, string>
     */
    private function namesFor(array $ids) : array
    {
        if ($ids === []) {
            return [];
        }

        return User::query()->whereIn('id', $ids)->get(['id', 'username', 'first_name'])->mapWithKeys(fn (User $u) => [
            (string) $u->id => StopDisplayName::for($u),
        ])->all();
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

    /** @return array{xp: int, won: bool, achievements: list<string>}|null */
    private function rewardsFor(StopGame $game, string $userId) : ?array
    {
        $part = GameParticipation::query()->where(['user_id' => $userId, 'game' => GameParticipation::GAME_STOP, 'room_id' => (string) $game->id])->first(['xp_awarded', 'won', 'created_at']);
        if (! $part) {
            return null;
        }

        // Logros de Stop desbloqueados al terminar esta partida (en el mismo minuto que su participación).
        $achievements = UserAchievement::query()->where('user_id', $userId)->where('unlocked_at', '>=', $part->created_at->copy()->subSeconds(5))
            ->whereHas('achievement', fn ($q) => $q->where('code', 'like', 'stop\_%'))->with('achievement:id,name')->get()
            ->map(fn (UserAchievement $u) => (string) $u->achievement->name)->values()->all();

        return ['xp' => (int) $part->xp_awarded, 'won' => (bool) $part->won, 'achievements' => $achievements];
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
