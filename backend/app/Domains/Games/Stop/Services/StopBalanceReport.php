<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Informe de balance de Stop sobre partidas terminadas: duración y uso de ¡STOP!,
 * calidad de las respuestas (cuánto cae en palabras desconocidas o inválidas), reparto de
 * puntos y estado del diccionario. Las alertas solo se calculan con datos suficientes.
 */
final class StopBalanceReport
{
    /** Partidas terminadas mínimas para que las alertas tengan sentido. */
    public const MIN_GAMES_FOR_ALERTS = 20;

    /** @return array<string, mixed> */
    public function generate(?CarbonInterface $since = null) : array
    {
        $games = StopGame::query()->where('status', StopGameStatus::FINISHED->value)
            ->whereIn('room_id', StopRoom::query()->where('is_practice', false)->select('id')) // la práctica contra bots no es juego real
            ->when($since, fn ($q) => $q->where('finished_at', '>=', $since));
        $gameIds = (clone $games)->pluck('id')->all();

        $report = [
            'games' => count($gameIds),
            'cancelled_games' => StopGame::query()->where('status', StopGameStatus::CANCELLED->value)
                ->whereIn('room_id', StopRoom::query()->where('is_practice', false)->select('id'))
                ->when($since, fn ($q) => $q->where('created_at', '>=', $since))->count(),
            'players' => 0, 'avg_players_per_game' => 0.0,
            // Partidas terminadas cuyo anfitrión abrió revancha (indica si el juego engancha); solo recuentos.
            'rematches' => $gameIds === [] ? 0 : StopGame::query()->whereIn('id', $gameIds)->whereNotNull('rematch_game_id')->count(),
            // Jugadores que abandonaron una partida en curso (solo el recuento, nunca quién).
            'players_left' => $gameIds === [] ? 0 : StopPlayer::query()->whereIn('game_id', $gameIds)->whereNotNull('left_at')->count(),
            'rounds' => ['closed' => 0, 'stopped_by_player' => 0, 'expired' => 0, 'stop_rate' => null, 'avg_stop_after_seconds' => null,
                'stop_bonus' => 0, 'stop_penalty' => 0, 'penalty_rate' => null],
            'answers' => ['total' => 0, 'fill_rate' => null, 'by_status' => [], 'by_reason' => [], 'unknown_rate' => null, 'invalid_rate' => null, 'points_distribution' => []],
            'letters' => [], 'categories' => [],
            'dictionary' => $this->dictionary(),
            'invitations' => $this->invitations($since),
            'top_unknown_words' => [],
            'reports' => ['total' => 0, 'by_reason' => [], 'hidden_answers' => 0, 'top_words' => []],
            'alerts' => [],
        ];

        if ($gameIds === []) {
            return $report;
        }

        $players = DB::table('stop_players')->whereIn('game_id', $gameIds)->whereNull('deleted_at')->groupBy('game_id')->selectRaw('game_id, COUNT(*) as n')->pluck('n', 'game_id');
        $report['players'] = (int) $players->sum();
        $report['avg_players_per_game'] = round($report['players'] / count($gameIds), 1);

        $rounds = StopRound::query()->whereIn('game_id', $gameIds)->where('status', StopRoundStatus::CLOSED->value)
            ->get(['id', 'game_id', 'letter', 'category_ids', 'started_at', 'stopped_at', 'stopped_by_user_id', 'stop_adjustment']);

        $report['rounds'] = $this->rounds($rounds);
        $report['answers'] = $this->answers($rounds, $players);
        $report['letters'] = $this->byLetter($rounds);
        $report['categories'] = $this->byCategory($rounds);
        $report['top_unknown_words'] = $this->topUnknown($rounds);
        $report['reports'] = $this->reports($gameIds);
        $report['alerts'] = $report['games'] >= self::MIN_GAMES_FOR_ALERTS ? $this->alerts($report) : [];

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<string>
     */
    private function alerts(array $report) : array
    {
        $alerts = [];
        $answers = $report['answers'];
        $rounds = $report['rounds'];

        if (($answers['unknown_rate'] ?? 0) > 0.30) {
            $alerts[] = 'Más del 30 % de las respuestas no está en el diccionario: amplíalo (ver palabras desconocidas más escritas) o revisa la cola de moderación.';
        }
        if (($answers['fill_rate'] ?? 1) < 0.60) {
            $alerts[] = 'Solo se rellena menos del 60 % de las casillas: las rondas pueden ser demasiado difíciles o cortas (revisa tiempo por ronda y letras).';
        }
        if (($rounds['stop_rate'] ?? 1) < 0.20) {
            $alerts[] = 'Casi nadie pulsa ¡STOP! (menos del 20 % de las rondas): el tiempo por ronda puede ser demasiado corto, o el botón no se entiende.';
        }
        if (($rounds['penalty_rate'] ?? 0) > 0.40) {
            $alerts[] = 'Más del 40 % de los ¡STOP! se penalizan: se pulsa antes de tener respuestas válidas; revisa la penalización o la ayuda en pantalla.';
        }
        foreach ($report['letters'] as $letter => $row) {
            if ($row['answers'] >= 30 && $row['unknown_rate'] > 0.50) {
                $alerts[] = "La letra {$letter} cae en palabras desconocidas más del 50 % de las veces: el diccionario es corto para esa letra.";
            }
        }
        $pending = 0;
        foreach ($report['dictionary'] as $key => $count) {
            if (str_ends_with((string) $key, ':pending')) {
                $pending += $count;
            }
        }
        if ($pending > 50) {
            $alerts[] = "Hay {$pending} palabras pendientes de moderación.";
        }

        return $alerts;
    }

    /**
     * @param \Illuminate\Support\Collection<int, StopRound>    $rounds
     * @param \Illuminate\Support\Collection<int|string, mixed> $players
     *
     * @return array<string, mixed>
     */
    private function answers($rounds, $players) : array
    {
        $roundIds = $rounds->pluck('id')->all();
        $base = fn () => DB::table('stop_answers')->whereIn('round_id', $roundIds)->whereNull('deleted_at');

        $byStatus = $base()->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $byReason = $base()->whereNotNull('reason')->groupBy('reason')->selectRaw('reason, COUNT(*) as n')->pluck('n', 'reason')->map(fn ($n) => (int) $n)->all();
        $points = $base()->where('status', 'valid')->groupBy('points')->selectRaw('points, COUNT(*) as n')->orderByDesc('points')->pluck('n', 'points')->map(fn ($n) => (int) $n)->all();

        $total = array_sum($byStatus);
        $expected = $rounds->sum(fn (StopRound $r) => (int) ($players[$r->game_id] ?? 0) * count($r->category_ids));
        $unknown = ($byReason['unknown_word'] ?? 0) + ($byReason['unknown_word_consensus'] ?? 0);
        $invalid = ($byStatus['invalid'] ?? 0);

        return [
            'total' => $total,
            'fill_rate' => $expected > 0 ? round($total / $expected, 3) : null,
            'by_status' => $byStatus,
            'by_reason' => $byReason,
            'unknown_rate' => $total > 0 ? round($unknown / $total, 3) : null,
            'invalid_rate' => $total > 0 ? round($invalid / $total, 3) : null,
            'points_distribution' => $points,
        ];
    }

    /**
     * @param \Illuminate\Support\Collection<int, StopRound> $rounds
     *
     * @return array<string, array<string, mixed>>
     */
    private function byCategory($rounds) : array
    {
        $names = StopCategory::query()->pluck('name', 'id');
        $rows = DB::table('stop_answers')->whereIn('round_id', $rounds->pluck('id')->all())->whereNull('deleted_at')
            ->groupBy('category_id')
            ->selectRaw("category_id, COUNT(*) as n, SUM(reason IN ('unknown_word', 'unknown_word_consensus')) as unknown, SUM(status = 'invalid') as invalid")->get();

        $out = [];
        foreach ($rows as $row) {
            $out[$names[$row->category_id] ?? (string) $row->category_id] = [
                'answers' => (int) $row->n,
                'unknown_rate' => round($row->unknown / $row->n, 3),
                'invalid_rate' => round($row->invalid / $row->n, 3),
            ];
        }
        ksort($out);

        return $out;
    }

    /**
     * Por letra: respuestas, % desconocidas y % inválidas (revela letras con diccionario corto).
     *
     * @param \Illuminate\Support\Collection<int, StopRound> $rounds
     *
     * @return array<string, array<string, mixed>>
     */
    private function byLetter($rounds) : array
    {
        $rows = DB::table('stop_answers as a')->join('stop_rounds as r', 'r.id', '=', 'a.round_id')
            ->whereIn('a.round_id', $rounds->pluck('id')->all())->whereNull('a.deleted_at')
            ->groupBy('r.letter')
            ->selectRaw("r.letter, COUNT(*) as n, SUM(a.reason IN ('unknown_word', 'unknown_word_consensus')) as unknown, SUM(a.status = 'invalid') as invalid")
            ->orderBy('r.letter')->get();

        $out = [];
        foreach ($rows as $row) {
            $out[$row->letter] = [
                'rounds' => $rounds->where('letter', $row->letter)->count(),
                'answers' => (int) $row->n,
                'unknown_rate' => round($row->unknown / $row->n, 3),
                'invalid_rate' => round($row->invalid / $row->n, 3),
            ];
        }

        return $out;
    }

    /** @return array<string, int> estado → palabras */
    private function dictionary() : array
    {
        return StopWord::query()->selectRaw("CONCAT(locale, ':', status) as k, COUNT(*) as n")->groupBy('locale', 'status')->pluck('n', 'k')
            ->map(fn ($n) => (int) $n)->all();
    }

    /**
     * Invitaciones directas creadas en la ventana, por estado, y la tasa de aceptación sobre las ya respondidas.
     * Solo cuentas: nunca quién invitó a quién.
     *
     * @return array{sent: int, by_status: array<string, int>, acceptance_rate: float|null}
     */
    private function invitations(?CarbonInterface $since) : array
    {
        $byStatus = DB::table('stop_invitations')->whereNull('deleted_at')
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        ksort($byStatus);

        $answered = ($byStatus['accepted'] ?? 0) + ($byStatus['declined'] ?? 0);

        return [
            'sent' => array_sum($byStatus),
            'by_status' => $byStatus,
            'acceptance_rate' => $answered > 0 ? round(($byStatus['accepted'] ?? 0) / $answered, 2) : null,
        ];
    }

    /**
     * Reportes de respuestas de estas partidas: recuentos por motivo, respuestas ocultadas a los demás y las palabras
     * más reportadas. Nunca quién reportó ni a quién.
     *
     * @param list<string> $gameIds
     *
     * @return array{total: int, by_reason: array<string, int>, hidden_answers: int, top_words: list<array{word: string, times: int}>}
     */
    private function reports(array $gameIds) : array
    {
        $byReason = DB::table('stop_answer_reports')->whereIn('game_id', $gameIds)->groupBy('reason')->selectRaw('reason, COUNT(*) as n')->pluck('n', 'reason')
            ->map(fn ($n) => (int) $n)->all();
        if ($byReason === []) {
            return ['total' => 0, 'by_reason' => [], 'hidden_answers' => 0, 'top_words' => []];
        }

        $threshold = max(1, (int) config('stop.reports.hide_threshold'));
        $hidden = DB::table('stop_answer_reports')->whereIn('game_id', $gameIds)->whereIn('reason', StopAnswerReportService::HIDING_REASONS)
            ->groupBy('answer_id')->havingRaw('COUNT(*) >= ?', [$threshold])->selectRaw('answer_id')->get()->count();
        $top = DB::table('stop_answer_reports as r')->join('stop_answers as a', 'a.id', '=', 'r.answer_id')->whereIn('r.game_id', $gameIds)
            ->groupBy('a.normalized')->selectRaw('a.normalized as word, COUNT(*) as n')->orderByDesc('n')->orderBy('a.normalized')->limit(10)->get()
            ->map(fn ($r) => ['word' => (string) $r->word, 'times' => (int) $r->n])->all();

        return ['total' => array_sum($byReason), 'by_reason' => $byReason, 'hidden_answers' => $hidden, 'top_words' => $top];
    }

    /**
     * @param \Illuminate\Support\Collection<int, StopRound> $rounds
     *
     * @return array<string, mixed>
     */
    private function rounds($rounds) : array
    {
        $stopped = $rounds->filter(fn (StopRound $r) => $r->stopped_by_user_id !== null);
        $afterSeconds = $stopped->filter(fn (StopRound $r) => $r->stopped_at && $r->started_at)
            ->map(fn (StopRound $r) => max(0, $r->stopped_at->getTimestamp() - $r->started_at->getTimestamp()));
        $bonus = $stopped->filter(fn (StopRound $r) => $r->stop_adjustment > 0)->count();
        $penalty = $stopped->filter(fn (StopRound $r) => $r->stop_adjustment < 0)->count();

        return [
            'closed' => $rounds->count(),
            'stopped_by_player' => $stopped->count(),
            'expired' => $rounds->count() - $stopped->count(),
            'stop_rate' => $rounds->isEmpty() ? null : round($stopped->count() / $rounds->count(), 3),
            'avg_stop_after_seconds' => $afterSeconds->isEmpty() ? null : round($afterSeconds->avg(), 1),
            'stop_bonus' => $bonus,
            'stop_penalty' => $penalty,
            'penalty_rate' => $stopped->isEmpty() ? null : round($penalty / $stopped->count(), 3),
        ];
    }

    /**
     * Palabras desconocidas más escritas: candidatas a entrar al diccionario.
     *
     * @param \Illuminate\Support\Collection<int, StopRound> $rounds
     *
     * @return list<array{word: string, category: string, times: int}>
     */
    private function topUnknown($rounds) : array
    {
        $names = StopCategory::query()->pluck('name', 'id');

        return DB::table('stop_answers')->whereIn('round_id', $rounds->pluck('id')->all())->whereNull('deleted_at')
            ->whereIn('reason', ['unknown_word', 'unknown_word_consensus'])->groupBy('category_id', 'normalized')
            ->selectRaw('category_id, normalized, COUNT(*) as n')->orderByDesc('n')->orderBy('normalized')->limit(10)->get()
            ->map(fn ($r) => ['word' => $r->normalized, 'category' => $names[$r->category_id] ?? (string) $r->category_id, 'times' => (int) $r->n])
            ->all();
    }
}
