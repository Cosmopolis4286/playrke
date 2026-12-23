<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Report;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use App\Models\Games\Trivia\TriviaParticipant;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Métricas de Trivia: calidad del banco de preguntas, embudo y abandono, economía por sala y disputas de premios.
 * Permiso: games.trivia.stats.view (el mismo de la pantalla de estadísticas).
 */
final class TriviaMetricsController extends Controller
{
    /** Respuestas mínimas para que una pregunta pueda marcarse como "muy fácil / difícil / clave dudosa". */
    private const MIN_SAMPLE = 30;

    /** GET /trivia/metrics/disputes?from=&to= */
    public function disputes(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $rows = $this->pg()->table('trivia_participants as p')
            ->join('trivia_rooms as r', 'r.id', '=', 'p.room_id')
            ->whereNull('p.deleted_at')->whereNotNull('p.disputed_at')->whereBetween('p.disputed_at', [$from, $to]);

        $byCode = (clone $rows)->groupBy('p.dispute_reason_code')->orderByDesc(DB::raw('COUNT(*)'))
            ->get(['p.dispute_reason_code as code', DB::raw('COUNT(*) as disputes'), DB::raw('COALESCE(SUM(p.prize_won), 0) as prize_amount')]);
        $labels = TriviaParticipant::DISPUTE_REASON_CODES;
        $hours = (clone $rows)->whereNotNull('r.ended_at')->selectRaw('AVG(EXTRACT(EPOCH FROM (p.disputed_at - r.ended_at)) / 3600.0) as h')->value('h');
        $total = (int) (clone $rows)->count();
        $winners = (int) $this->pg()->table('trivia_participants as p')->join('trivia_rooms as r', 'r.id', '=', 'p.room_id')
            ->whereNull('p.deleted_at')->where('p.prize_won', '>', 0)->whereBetween('r.ended_at', [$from, $to])->count();

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'total' => $total,
            'winners_in_range' => $winners,
            'dispute_pct' => $winners > 0 ? round($total / $winners * 100, 1) : null,
            'avg_hours_after_room_end' => $hours !== null ? round((float) $hours, 1) : null,
            'by_code' => $byCode->map(fn ($r) => [
                'code' => $r->code ?? 'other', 'label' => $labels[$r->code ?? 'other'] ?? ($r->code ?? 'other'),
                'disputes' => (int) $r->disputes, 'prize_amount' => round((float) $r->prize_amount, 2),
            ])->all(),
            'recent' => (clone $rows)->orderByDesc('p.disputed_at')->limit(15)
                ->get(['r.code as room_code', 'r.title', 'p.dispute_reason_code as code', 'p.dispute_reason as reason', 'p.disputed_at', 'p.prize_won'])
                ->map(fn ($r) => [
                    'room_code' => $r->room_code, 'title' => $r->title, 'code' => $r->code ?? 'other', 'reason' => $r->reason,
                    'disputed_at' => (string) $r->disputed_at, 'prize_won' => round((float) $r->prize_won, 2),
                ])->all(),
        ]);
    }

    /** GET /trivia/metrics/economy?from=&to= */
    public function economy(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $rooms = $this->pg()->table('trivia_rooms')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to]);

        $closed = (clone $rooms)->where('status', 'closed')->orderByDesc('created_at')->limit(200)
            ->get(['id', 'code', 'title', 'category', 'max_players', 'current_players', 'prize_currency_id', 'sponsor_prize', 'prize_model', 'created_at']);

        $perRoom = $this->pg()->table('trivia_participants')->whereNull('deleted_at')->whereIn('room_id', $closed->pluck('id'))
            ->where('status', '!=', 'abandoned')->groupBy('room_id')
            ->get(['room_id', DB::raw('COUNT(*) as players'), DB::raw('COALESCE(SUM(paid_amount_usd), 0) as entries_usd'),
                DB::raw("COALESCE(SUM(CASE WHEN prize_status = 'claimed' THEN prize_won ELSE 0 END), 0) as paid"),
                DB::raw("COALESCE(SUM(CASE WHEN prize_status = 'disputed' THEN prize_won ELSE 0 END), 0) as reversed")])
            ->keyBy('room_id');

        $rates = ExchangeRate::where('status', 'ACTIVE')->orderBy('created_at')->pluck('amount', 'currency_id');
        $usd = fn (float $amount, ?string $currency) : float => ($currency !== null && (float) ($rates[$currency] ?? 0) > 0) ? $amount / (float) $rates[$currency] : $amount;

        $list = $closed->map(function($r) use ($perRoom, $usd) {
            $p = $perRoom[$r->id] ?? null;
            $entries = round((float) ($p->entries_usd ?? 0), 2);
            $prizes = round($usd((float) ($p->paid ?? 0), $r->prize_currency_id), 2);
            $sponsor = round($usd((float) $r->sponsor_prize, $r->prize_currency_id), 2);

            return [
                'code' => $r->code, 'title' => $r->title, 'category' => $r->category, 'prize_model' => $r->prize_model,
                'players' => (int) ($p->players ?? 0), 'max_players' => (int) $r->max_players,
                'occupancy_pct' => $r->max_players > 0 ? round(((int) ($p->players ?? 0)) / $r->max_players * 100, 1) : null,
                'entries_usd' => $entries, 'sponsor_usd' => $sponsor, 'prizes_usd' => $prizes,
                'margin_usd' => round($entries + $sponsor - $prizes, 2),
            ];
        })->all();

        $sum = fn (string $k) => round(array_sum(array_column($list, $k)), 2);
        $occ = array_filter(array_column($list, 'occupancy_pct'), fn ($v) => $v !== null);
        $byCategory = collect($list)->groupBy(fn ($r) => $r['category'] ?: 'Sin categoría')->map(fn ($rows, $cat) => [
            'category' => $cat, 'rooms' => $rows->count(), 'players' => $rows->sum('players'),
            'entries_usd' => round($rows->sum('entries_usd'), 2), 'margin_usd' => round($rows->sum('margin_usd'), 2),
        ])->sortByDesc('entries_usd')->values()->all();

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'rooms_created' => (int) (clone $rooms)->count(),
            'rooms_closed' => count($list),
            'rooms_cancelled' => (int) (clone $rooms)->where('status', 'cancelled')->count(),
            'totals' => ['entries_usd' => $sum('entries_usd'), 'sponsor_usd' => $sum('sponsor_usd'), 'prizes_usd' => $sum('prizes_usd'), 'margin_usd' => $sum('margin_usd')],
            'avg_occupancy_pct' => $occ !== [] ? round(array_sum($occ) / count($occ), 1) : null,
            'by_category' => $byCategory,
            'rooms' => array_slice($list, 0, 30),
            'note' => 'Margen = entradas + patrocinio − premios pagados (los revertidos por disputa no cuentan). Premios convertidos con la tasa activa actual.',
        ]);
    }

    /** GET /trivia/metrics/funnel?from=&to= */
    public function funnel(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $roomIds = $this->pg()->table('trivia_rooms')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to])->pluck('id');
        $parts = fn () => $this->pg()->table('trivia_participants as p')->whereNull('p.deleted_at')->whereIn('p.room_id', $roomIds);

        $registered = (int) $parts()->count();
        $confirmed = (int) $parts()->whereNotNull('p.confirmed_at')->count();
        $abandoned = (int) $parts()->where('p.status', 'abandoned')->count();
        $played = (int) $parts()->whereExists(function($q) {
            $q->selectRaw('1')->from('trivia_games as g')->join('trivia_answers as a', 'a.game_id', '=', 'g.id')
                ->whereColumn('g.room_id', 'p.room_id')->whereColumn('a.player_id', 'p.user_id')->whereNull('a.deleted_at');
        })->count();
        $finished = (int) $parts()->whereExists(function($q) {
            $q->selectRaw('1')->from('trivia_games as g')->join('trivia_scores as s', 's.game_id', '=', 'g.id')
                ->whereColumn('g.room_id', 'p.room_id')->whereColumn('s.player_id', 'p.user_id')->whereNull('s.deleted_at');
        })->count();
        $won = (int) $parts()->where('p.prize_won', '>', 0)->count();
        $pct = fn (int $n) => $registered > 0 ? round($n / $registered * 100, 1) : null;

        $curve = $this->pg()->table('trivia_game_questions as gq')->join('trivia_games as g', 'g.id', '=', 'gq.game_id')
            ->whereNull('gq.deleted_at')->whereNotNull('gq.answered_count')->whereIn('g.room_id', $roomIds)
            ->groupBy('gq.order_index')->orderBy('gq.order_index')
            ->get(['gq.order_index', DB::raw('SUM(gq.players_count) as players'), DB::raw('SUM(gq.answered_count) as answered'), DB::raw('COUNT(*) as games')])
            ->map(fn ($r) => [
                'question' => (int) $r->order_index, 'games' => (int) $r->games,
                'players' => (int) $r->players, 'answered' => (int) $r->answered,
                'answered_pct' => $r->players > 0 ? round($r->answered / $r->players * 100, 1) : null,
            ])->all();

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'rooms' => $this->pg()->table('trivia_rooms')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to])->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status')->map(fn ($v) => (int) $v)->all(),
            'funnel' => [
                ['step' => 'registered', 'label' => 'Inscritos', 'count' => $registered, 'pct' => $registered > 0 ? 100.0 : null],
                ['step' => 'confirmed', 'label' => 'Confirmados / pagaron', 'count' => $confirmed, 'pct' => $pct($confirmed)],
                ['step' => 'played', 'label' => 'Respondieron al menos una', 'count' => $played, 'pct' => $pct($played)],
                ['step' => 'finished', 'label' => 'Terminaron la partida', 'count' => $finished, 'pct' => $pct($finished)],
                ['step' => 'won', 'label' => 'Ganaron premio', 'count' => $won, 'pct' => $pct($won)],
            ],
            'lobby_abandoned' => $abandoned,
            'lobby_abandoned_pct' => $pct($abandoned),
            'curve' => $curve,
            'curve_note' => 'La curva usa solo partidas posteriores a la activación de este registro.',
        ]);
    }

    public function page() : Response
    {
        return Inertia::render('Games/Trivia/Metrics', ['title' => 'Métricas de Trivia']);
    }

    /** GET /trivia/metrics/questions?from=&to= */
    public function questions(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $base = fn () => $this->pg()->table('trivia_answers as a')->whereNull('a.deleted_at')->whereBetween('a.created_at', [$from, $to]);

        $stats = $base()->groupBy('a.question_id')->get([
            'a.question_id', DB::raw('COUNT(*) as answers'), DB::raw('COUNT(DISTINCT a.game_id) as games'),
            DB::raw('SUM(CASE WHEN a.is_correct THEN 1 ELSE 0 END) as correct'),
            DB::raw('AVG(CASE WHEN a.selected_option_index >= 0 THEN a.response_time_ms END) as avg_ms'),
            DB::raw('SUM(CASE WHEN a.selected_option_index < 0 THEN 1 ELSE 0 END) as skipped'),
        ])->keyBy('question_id');

        $picks = [];
        foreach ($base()->where('a.selected_option_index', '>=', 0)->groupBy('a.question_id', 'a.selected_option_index')
            ->get(['a.question_id', 'a.selected_option_index as opt', DB::raw('COUNT(*) as n')]) as $r) {
            $picks[$r->question_id][(int) $r->opt] = (int) $r->n;
        }

        $questions = $this->pg()->table('trivia_questions')->whereIn('id', $stats->keys())
            ->get(['id', 'question_text', 'category', 'difficulty', 'correct_option_index', 'times_used', 'is_active'])->keyBy('id');

        $rows = [];
        foreach ($stats as $id => $s) {
            $q = $questions[$id] ?? null;
            $answers = (int) $s->answers;
            $answeredReal = max(1, $answers - (int) $s->skipped);
            $correctPct = round($s->correct / max(1, $answers) * 100, 1);
            $top = $picks[$id] ?? [];
            arsort($top);
            $topOpt = $top !== [] ? array_key_first($top) : null;
            $topPct = $topOpt !== null ? round($top[$topOpt] / $answeredReal * 100, 1) : null;
            $flags = [];
            if ($answers >= self::MIN_SAMPLE) {
                if ($correctPct >= 95) {
                    $flags[] = 'too_easy';
                }
                if ($correctPct <= 10) {
                    $flags[] = 'too_hard';
                }
                if ($q && $topOpt !== null && $topOpt !== (int) $q->correct_option_index && $topPct >= 50) {
                    $flags[] = 'suspect_key';
                }
            }
            $rows[] = [
                'question_id' => (string) $id, 'text' => $q ? mb_substr((string) $q->question_text, 0, 120) : '(eliminada)',
                'category' => $q->category ?? null, 'difficulty' => $q->difficulty ?? null, 'is_active' => (bool) ($q->is_active ?? false),
                'times_used' => (int) ($q->times_used ?? 0), 'games' => (int) $s->games, 'answers' => $answers,
                'correct_pct' => $correctPct, 'avg_ms' => $s->avg_ms !== null ? (int) round((float) $s->avg_ms) : null,
                'skipped_pct' => round($s->skipped / max(1, $answers) * 100, 1),
                'top_option' => $topOpt, 'top_option_pct' => $topPct, 'correct_option' => $q ? (int) $q->correct_option_index : null,
                'flags' => $flags,
            ];
        }
        usort($rows, fn ($a, $b) => [count($b['flags']), $b['answers']] <=> [count($a['flags']), $a['answers']]);

        $group = function(string $key) use ($rows) {
            return collect($rows)->groupBy(fn ($r) => $r[$key] ?: 'Sin dato')->map(fn ($g, $k) => [
                'key' => $k, 'questions' => $g->count(), 'answers' => $g->sum('answers'),
                'correct_pct' => round($g->sum(fn ($r) => $r['correct_pct'] * $r['answers']) / max(1, $g->sum('answers')), 1),
                'avg_ms' => (int) round($g->filter(fn ($r) => $r['avg_ms'] !== null)->avg('avg_ms') ?? 0),
            ])->sortByDesc('answers')->values()->all();
        };

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'min_sample' => self::MIN_SAMPLE,
            'questions_answered' => count($rows),
            'active_without_answers' => (int) $this->pg()->table('trivia_questions')->whereNull('deleted_at')->where('is_active', true)->whereNotIn('id', $stats->keys())->count(),
            'flagged' => count(array_filter($rows, fn ($r) => $r['flags'] !== [])),
            'by_category' => $group('category'),
            'by_difficulty' => $group('difficulty'),
            'questions' => array_slice($rows, 0, 100),
        ]);
    }

    private function pg() : \Illuminate\Database\Connection
    {
        return DB::connection('pgsql_trivia');
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request) : array
    {
        $data = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date|after_or_equal:from']);
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return [$from, $to];
    }

    /** @return array{from: string, to: string} */
    private function rangeOut(Carbon $from, Carbon $to) : array
    {
        return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    }
}
