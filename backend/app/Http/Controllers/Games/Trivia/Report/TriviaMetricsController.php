<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Trivia\Report;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use App\Models\Games\Trivia\TriviaParticipant;
use App\Models\User;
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

    /** GET /trivia/metrics/anticheat?from=&to= */
    public function anticheat(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $flags = fn () => DB::table('anti_cheat_flags')->where('game_slug', 'trivia')->whereBetween('created_at', [$from, $to]);
        $labels = collect(\App\Enums\Games\Common\AntiCheatSignalType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]);

        $bySignal = $flags()->groupBy('signal_type')->orderByDesc(DB::raw('COUNT(*)'))->get(['signal_type', DB::raw('COUNT(*) as flags'), DB::raw('COUNT(DISTINCT user_id) as users'), DB::raw('COALESCE(SUM(triggered_suspension), 0) as suspensions')])
            ->map(fn ($r) => ['signal' => $r->signal_type, 'label' => $labels[$r->signal_type] ?? $r->signal_type, 'flags' => (int) $r->flags, 'users' => (int) $r->users, 'suspensions' => (int) $r->suspensions])->all();

        $susp = DB::table('user_suspensions as s')->join('anti_cheat_flags as f', 'f.id', '=', 's.triggering_flag_id')
            ->where('f.game_slug', 'trivia')->whereBetween('s.created_at', [$from, $to]);
        $outcomes = (clone $susp)->whereNotNull('s.resolved_at')->groupBy('s.outcome')->selectRaw('s.outcome, COUNT(*) as n')->pluck('n', 'outcome');
        $confirmed = (int) ($outcomes['confirmed'] ?? 0);
        $falsePos = (int) ($outcomes['false_positive'] ?? 0);

        $answers = (int) $this->pg()->table('trivia_answers')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to])->count();
        $flagTotal = (int) $flags()->count();

        $topGames = $flags()->whereNotNull('game_id')->groupBy('game_id')->orderByDesc(DB::raw('COUNT(*)'))->limit(10)->pluck(DB::raw('COUNT(*)'), 'game_id');
        $rooms = $this->pg()->table('trivia_games as g')->join('trivia_rooms as r', 'r.id', '=', 'g.room_id')->whereIn('g.id', $topGames->keys())->get(['g.id', 'r.code', 'r.title'])->keyBy('id');

        // Jugadores con velocidad y aciertos poco humanos: muchas respuestas, rápidas y casi todas correctas.
        $fastMs = (int) config('anticheat.trivia.suspicious_avg_ms', 1200);
        $suspects = $this->pg()->table('trivia_answers')->whereNull('deleted_at')->where('selected_option_index', '>=', 0)->whereBetween('created_at', [$from, $to])
            ->groupBy('player_id')->havingRaw('COUNT(*) >= 20 AND AVG(response_time_ms) < ? AND SUM(CASE WHEN is_correct THEN 1 ELSE 0 END) * 1.0 / COUNT(*) >= 0.9', [$fastMs])
            ->orderByRaw('AVG(response_time_ms)')->limit(10)
            ->get(['player_id', DB::raw('COUNT(*) as answers'), DB::raw('ROUND(AVG(response_time_ms)) as avg_ms'), DB::raw('ROUND(100.0 * SUM(CASE WHEN is_correct THEN 1 ELSE 0 END) / COUNT(*), 1) as correct_pct')]);
        $names = User::whereIn('id', $suspects->pluck('player_id'))->pluck('username', 'id');

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'flags' => ['total' => $flagTotal, 'users' => (int) $flags()->distinct()->count('user_id'), 'per_1000_answers' => $answers > 0 ? round($flagTotal / $answers * 1000, 2) : null, 'by_signal' => $bySignal],
            'suspensions' => [
                'created' => (int) (clone $susp)->count(), 'resolved' => (int) (clone $susp)->whereNotNull('s.resolved_at')->count(),
                'confirmed' => $confirmed, 'false_positive' => $falsePos,
                'false_positive_pct' => ($confirmed + $falsePos) > 0 ? round($falsePos / ($confirmed + $falsePos) * 100, 1) : null,
            ],
            'top_games' => $topGames->map(fn ($n, $gid) => ['game_id' => (string) $gid, 'room' => $rooms[$gid]->title ?? '—', 'room_code' => $rooms[$gid]->code ?? null, 'flags' => (int) $n])->values()->all(),
            'fast_accurate_players' => $suspects->map(fn ($r) => [
                'username' => $names[$r->player_id] ?? ('#' . substr((string) $r->player_id, -6)), 'answers' => (int) $r->answers,
                'avg_ms' => (int) $r->avg_ms, 'correct_pct' => (float) $r->correct_pct,
            ])->all(),
            'fast_threshold_ms' => $fastMs,
        ]);
    }

    /** GET /trivia/metrics/difficulty?from=&to= — dificultad declarada vs real, por categoría. */
    public function difficulty(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        [$rows] = $this->questionRows($from, $to);
        $real = fn (float $pct) => $pct >= 75 ? 'easy' : ($pct >= 40 ? 'medium' : 'hard');

        $matrix = collect($rows)->groupBy(fn ($r) => ($r['category'] ?: 'Sin categoría') . '|' . ($r['difficulty'] ?: 'sin dato'))->map(function($g, $k) {
            [$cat, $diff] = explode('|', $k);
            $answers = $g->sum('answers');

            return [
                'category' => $cat, 'declared' => $diff, 'questions' => $g->count(), 'answers' => $answers,
                'correct_pct' => round($g->sum(fn ($r) => $r['correct_pct'] * $r['answers']) / max(1, $answers), 1),
                'avg_ms' => (int) round($g->filter(fn ($r) => $r['avg_ms'] !== null)->avg('avg_ms') ?? 0),
            ];
        })->sortBy([['category', 'asc'], ['declared', 'asc']])->values()->all();

        $mismatches = collect($rows)->filter(fn ($r) => $r['answers'] >= self::MIN_SAMPLE && in_array($r['difficulty'], ['easy', 'medium', 'hard'], true) && $real($r['correct_pct']) !== $r['difficulty'])
            ->map(fn ($r) => ['question_id' => $r['question_id'], 'text' => $r['text'], 'category' => $r['category'], 'declared' => $r['difficulty'], 'real' => $real($r['correct_pct']), 'correct_pct' => $r['correct_pct'], 'answers' => $r['answers']])
            ->sortByDesc('answers')->values();

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'min_sample' => self::MIN_SAMPLE,
            'thresholds' => ['easy_from_pct' => 75, 'hard_below_pct' => 40],
            'matrix' => $matrix,
            'mismatch_count' => $mismatches->count(),
            'mismatches' => $mismatches->take(50)->all(),
        ]);
    }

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

    /** GET /trivia/metrics/latency?from=&to= — retraso y respuestas tardías por dispositivo y tipo de conexión. */
    public function latency(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $base = fn () => $this->pg()->table('trivia_answers')->whereNull('deleted_at')->whereBetween('created_at', [$from, $to])->whereNotNull('net_delay_ms');
        $group = function(string $column) use ($base) {
            return $base()->groupBy(DB::raw("COALESCE({$column}, 'desconocido')"))->orderByDesc(DB::raw('COUNT(*)'))->get([
                DB::raw("COALESCE({$column}, 'desconocido') as key"), DB::raw('COUNT(*) as answers'),
                DB::raw('AVG(net_delay_ms) as avg_delay'), DB::raw('percentile_cont(0.95) WITHIN GROUP (ORDER BY net_delay_ms) as p95_delay'),
                DB::raw('SUM(CASE WHEN is_late THEN 1 ELSE 0 END) as late'),
                DB::raw('SUM(CASE WHEN is_correct THEN 1 ELSE 0 END) as correct'),
            ])->map(fn ($r) => [
                'key' => $r->key, 'answers' => (int) $r->answers, 'avg_delay_ms' => (int) round((float) $r->avg_delay), 'p95_delay_ms' => (int) round((float) $r->p95_delay),
                'late_pct' => round($r->late / max(1, $r->answers) * 100, 1), 'correct_pct' => round($r->correct / max(1, $r->answers) * 100, 1),
            ])->all();
        };

        $total = (int) $base()->count();
        $buckets = $base()->selectRaw("CASE WHEN net_delay_ms < 100 THEN '0-100' WHEN net_delay_ms < 300 THEN '100-300' WHEN net_delay_ms < 1000 THEN '300-1000' ELSE '1000+' END as b, "
            . 'COUNT(*) as n, SUM(CASE WHEN is_late THEN 1 ELSE 0 END) as late')->groupBy('b')->get()->keyBy('b');

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'answers' => $total,
            'network_known_pct' => $total > 0 ? round((int) $base()->whereNotNull('network_type')->count() / $total * 100, 1) : null,
            'by_device' => $group('device'),
            'by_network' => $group('network_type'),
            'by_delay' => collect(['0-100', '100-300', '300-1000', '1000+'])->map(fn ($b) => [
                'bucket' => $b, 'answers' => (int) ($buckets[$b]->n ?? 0),
                'late_pct' => ($buckets[$b]->n ?? 0) > 0 ? round($buckets[$b]->late / $buckets[$b]->n * 100, 1) : null,
            ])->all(),
            'note' => 'Retraso = tiempo medido por el servidor − tiempo que reporta el cliente (cota de lo que tardó la respuesta en llegar). El tipo de conexión solo existe en navegadores que lo exponen (Chrome/Android); Safari y Firefox quedan como «desconocido». Solo respuestas posteriores a esta función.',
        ]);
    }

    public function page() : Response
    {
        return Inertia::render('Games/Trivia/Metrics', ['title' => 'Métricas de Trivia']);
    }

    /** GET /trivia/metrics/peak-hours?from=&to= — cuándo se inscribe y juega la gente (hora de la aplicación). */
    public function peakHours(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $regs = $this->pg()->table('trivia_participants')->whereNull('deleted_at')->where('status', '!=', 'abandoned')->whereBetween('created_at', [$from, $to])
            ->selectRaw('EXTRACT(DOW FROM created_at)::int as dow, EXTRACT(HOUR FROM created_at)::int as hour, COUNT(*) as n')->groupBy('dow', 'hour')->get();
        $games = $this->pg()->table('trivia_games')->whereNull('deleted_at')->whereNotNull('started_at')->whereBetween('started_at', [$from, $to])
            ->selectRaw('EXTRACT(DOW FROM started_at)::int as dow, EXTRACT(HOUR FROM started_at)::int as hour, COUNT(*) as games, COALESCE(SUM(player_count), 0) as players')->groupBy('dow', 'hour')->get();
        $fill = $this->pg()->table('trivia_rooms')->whereNull('deleted_at')->where('status', 'closed')->whereNotNull('started_at')->where('max_players', '>', 0)->whereBetween('started_at', [$from, $to])
            ->selectRaw('EXTRACT(HOUR FROM started_at)::int as hour, AVG(current_players * 100.0 / max_players) as occ')->groupBy('hour')->pluck('occ', 'hour');

        $heat = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($regs as $r) {
            $heat[(int) $r->dow][(int) $r->hour] = (int) $r->n;
        }
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $g = $games->where('hour', $h);
            $hours[] = [
                'hour' => $h, 'registrations' => array_sum(array_column($heat, $h)),
                'games' => (int) $g->sum('games'), 'players' => (int) $g->sum('players'),
                'avg_occupancy_pct' => isset($fill[$h]) ? round((float) $fill[$h], 1) : null,
            ];
        }
        $days = [];
        foreach (['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'] as $d => $label) {
            $g = $games->where('dow', $d);
            $days[] = ['dow' => $d, 'label' => $label, 'registrations' => array_sum($heat[$d]), 'games' => (int) $g->sum('games'), 'players' => (int) $g->sum('players')];
        }
        $peak = collect($hours)->sortByDesc('registrations')->first();

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'timezone' => config('app.timezone'),
            'peak_hour' => ($peak && $peak['registrations'] > 0) ? $peak['hour'] : null,
            'by_hour' => $hours,
            'by_weekday' => $days,
            'heatmap' => $heat,
        ]);
    }

    /** GET /trivia/metrics/powerups?from=&to= */
    public function powerups(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $uses = fn () => $this->pg()->table('trivia_powerup_uses as u')->whereBetween('u.created_at', [$from, $to]);

        $answers = $this->pg()->table('trivia_answers as a')->whereNull('a.deleted_at')->where('a.selected_option_index', '>=', 0)->whereBetween('a.created_at', [$from, $to]);
        $baseTotal = (int) (clone $answers)->count();
        $baseCorrect = (int) (clone $answers)->where('a.is_correct', true)->count();
        $baseline = $baseTotal > 0 ? round($baseCorrect / $baseTotal * 100, 1) : null;

        $labels = collect(\App\Domains\Games\Trivia\Enums\TriviaPowerUpType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]);
        $byType = $uses()->groupBy('u.type')->orderByDesc(DB::raw('COUNT(*)'))->get([
            'u.type', DB::raw('COUNT(*) as uses'), DB::raw("SUM(CASE WHEN u.source = 'ticket' THEN 1 ELSE 0 END) as tickets"),
            DB::raw('COUNT(DISTINCT u.user_id) as users'),
        ])->map(function($r) use ($uses, $baseline) {
            // Acierto en la pregunta donde lo usó (saltar no tiene respuesta que medir).
            $a = $uses()->where('u.type', $r->type)
                ->join('trivia_answers as a', fn ($j) => $j->on('a.game_id', '=', 'u.game_id')->on('a.player_id', '=', 'u.user_id')->on('a.question_id', '=', 'u.question_id'))
                ->whereNull('a.deleted_at')->where('a.selected_option_index', '>=', 0)
                ->first([DB::raw('COUNT(*) as n'), DB::raw('SUM(CASE WHEN a.is_correct THEN 1 ELSE 0 END) as c')]);
            $n = (int) ($a->n ?? 0);
            $pct = $n > 0 ? round((int) $a->c / $n * 100, 1) : null;

            return [
                'type' => $r->type, 'uses' => (int) $r->uses, 'free' => (int) $r->uses - (int) $r->tickets, 'tickets' => (int) $r->tickets,
                'users' => (int) $r->users, 'answered' => $n, 'correct_pct' => $pct,
                'lift_pts' => ($pct !== null && $baseline !== null) ? round($pct - $baseline, 1) : null,
            ];
        })->map(fn ($r) => $r + ['label' => $labels[$r['type']] ?? $r['type']])->all();

        // ¿Ganan más quienes los usan? Solo salas donde hubo al menos un uso, para comparar con los que no.
        $roomIds = $uses()->distinct()->pluck('u.room_id');
        $cmp = $this->pg()->table('trivia_participants as p')->whereNull('p.deleted_at')->where('p.status', '!=', 'abandoned')->whereIn('p.room_id', $roomIds)
            ->selectRaw('EXISTS (SELECT 1 FROM trivia_powerup_uses x WHERE x.room_id = p.room_id AND x.user_id = p.user_id) as used, COUNT(*) as players, '
                . 'SUM(CASE WHEN p.prize_won > 0 THEN 1 ELSE 0 END) as winners')
            ->groupBy(DB::raw('EXISTS (SELECT 1 FROM trivia_powerup_uses x WHERE x.room_id = p.room_id AND x.user_id = p.user_id)'))->get()->keyBy(fn ($r) => $r->used ? 'used' : 'not_used');
        $shape = fn ($r) => ['players' => (int) ($r->players ?? 0), 'winners' => (int) ($r->winners ?? 0),
            'win_pct' => ($r->players ?? 0) > 0 ? round($r->winners / $r->players * 100, 1) : null];
        $total = (int) $uses()->count();
        $tickets = (int) $uses()->where('u.source', 'ticket')->count();

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'total_uses' => $total,
            'users' => (int) $uses()->distinct()->count('u.user_id'),
            'ticket_pct' => $total > 0 ? round($tickets / $total * 100, 1) : null,
            'baseline_correct_pct' => $baseline,
            'by_type' => $byType,
            'players_vs_winners' => ['used' => $shape($cmp['used'] ?? null), 'not_used' => $shape($cmp['not_used'] ?? null)],
            'note' => 'Aciertos medidos en la pregunta donde se usó (vs. el acierto general del rango). El uso empezó a registrarse con esta función.',
        ]);
    }

    /** GET /trivia/metrics/pvp?from=&to= — partida rápida PvP: búsquedas, espera, mesas, dinero y señales de abuso. */
    public function pvp(Request $request, \App\Domains\Games\Trivia\Services\TriviaPvpMetricsService $metrics) : JsonResponse
    {
        [$from, $to] = $this->range($request);

        return response()->json($metrics->report($from, $to));
    }

    /** GET /trivia/metrics/questions?from=&to= */
    public function questions(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        [$rows, $answeredIds] = $this->questionRows($from, $to);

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
            'active_without_answers' => (int) $this->pg()->table('trivia_questions')->whereNull('deleted_at')->where('is_active', true)->whereNotIn('id', $answeredIds)->count(),
            'flagged' => count(array_filter($rows, fn ($r) => $r['flags'] !== [])),
            'by_category' => $group('category'),
            'by_difficulty' => $group('difficulty'),
            'questions' => array_slice($rows, 0, 100),
        ]);
    }

    /**
     * GET /trivia/metrics/responsible-gaming?from=&to= — eficacia de los límites y la autoexclusión en Trivia.
     * Solo conteos: nunca los montos de límite de un jugador concreto ni su identidad.
     */
    public function responsibleGaming(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);

        $blocked = $this->pg()->table('trivia_blocked_joins')->whereBetween('created_at', [$from, $to]);
        $byReason = (clone $blocked)->selectRaw('reason, COUNT(*) as n')->groupBy('reason')->pluck('n', 'reason');
        $byPeriod = (clone $blocked)->whereNotNull('period')->selectRaw('period, COUNT(*) as n')->groupBy('period')->pluck('n', 'period');
        $total = (int) (clone $blocked)->count();

        $paidJoins = (int) $this->pg()->table('trivia_participants')->whereNull('deleted_at')->where('paid_amount', '>', 0)
            ->whereBetween('registered_at', [$from, $to])->count();

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'players_with_limits' => (int) DB::table('player_gaming_limits')->where(fn ($q) => $q
                ->whereNotNull('daily_limit_usd')->orWhereNotNull('weekly_limit_usd')->orWhereNotNull('monthly_limit_usd'))->count(),
            'self_excluded_now' => (int) DB::table('player_gaming_limits')->where('self_excluded_until', '>', now())->count(),
            'blocked' => [
                'total' => $total,
                'users' => (int) (clone $blocked)->distinct()->count('user_id'),
                'by_reason' => ['self_excluded' => (int) ($byReason['self_excluded'] ?? 0), 'limit_exceeded' => (int) ($byReason['limit_exceeded'] ?? 0)],
                'by_period' => ['daily' => (int) ($byPeriod['daily'] ?? 0), 'weekly' => (int) ($byPeriod['weekly'] ?? 0), 'monthly' => (int) ($byPeriod['monthly'] ?? 0)],
                'amount_usd' => round((float) (clone $blocked)->sum('amount_usd'), 2),
            ],
            'paid_joins' => $paidJoins,
            'blocked_pct' => ($total + $paidJoins) > 0 ? round($total / ($total + $paidJoins) * 100, 1) : null,
        ]);
    }

    /** GET /trivia/metrics/retention?from=&to= — jugadores nuevos de Trivia y si vuelven. */
    public function retention(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);
        $rows = $this->pg()->table(DB::raw('(SELECT user_id, created_at, paid_amount_usd, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY created_at) AS rn '
            . "FROM trivia_participants WHERE deleted_at IS NULL AND status <> 'abandoned') t"))->where('t.rn', '<=', 2)->get(['t.user_id', 't.created_at', 't.paid_amount_usd', 't.rn']);

        $first = [];
        $second = [];
        foreach ($rows as $r) {
            if ((int) $r->rn === 1) {
                $first[(string) $r->user_id] = $r;
            } else {
                $second[(string) $r->user_id] = Carbon::parse($r->created_at);
            }
        }
        $cohort = array_filter($first, fn ($r) => Carbon::parse($r->created_at)->between($from, $to));

        $signup = [];
        foreach (array_chunk(array_keys($cohort), 1000) as $chunk) {
            foreach (User::whereIn('id', $chunk)->pluck('created_at', 'id') as $id => $at) {
                $signup[(string) $id] = $at;
            }
        }

        $stat = fn () => ['new' => 0, 'eligible7' => 0, 'back7' => 0, 'eligible30' => 0, 'back30' => 0, 'paid' => 0];
        $total = $stat();
        $weeks = [];
        $buckets = ['same_day' => 0, 'within_week' => 0, 'older' => 0];
        foreach ($cohort as $uid => $r) {
            $at = Carbon::parse($r->created_at);
            $w = $at->copy()->startOfWeek()->toDateString();
            $weeks[$w] ??= $stat();
            foreach ([&$total, &$weeks[$w]] as &$t) {
                $t['new']++;
                $t['paid'] += (float) $r->paid_amount_usd > 0 ? 1 : 0;
                if ($at->copy()->addDays(7)->lte(now())) {
                    $t['eligible7']++;
                    $t['back7'] += isset($second[$uid]) && $second[$uid]->lte($at->copy()->addDays(7)) ? 1 : 0;
                }
                if ($at->copy()->addDays(30)->lte(now())) {
                    $t['eligible30']++;
                    $t['back30'] += isset($second[$uid]) && $second[$uid]->lte($at->copy()->addDays(30)) ? 1 : 0;
                }
            }
            unset($t);
            if (isset($signup[$uid])) {
                $days = Carbon::parse($signup[$uid])->diffInDays($at, false);
                $buckets[$days < 1 ? 'same_day' : ($days <= 7 ? 'within_week' : 'older')]++;
            }
        }
        $out = fn (array $t) => [
            'new_players' => $t['new'],
            'paid_first_pct' => $t['new'] > 0 ? round($t['paid'] / $t['new'] * 100, 1) : null,
            'd7' => ['eligible' => $t['eligible7'], 'returned' => $t['back7'], 'pct' => $t['eligible7'] > 0 ? round($t['back7'] / $t['eligible7'] * 100, 1) : null],
            'd30' => ['eligible' => $t['eligible30'], 'returned' => $t['back30'], 'pct' => $t['eligible30'] > 0 ? round($t['back30'] / $t['eligible30'] * 100, 1) : null],
        ];
        ksort($weeks);

        return response()->json([
            'range' => $this->rangeOut($from, $to),
            'totals' => $out($total),
            'by_week' => collect($weeks)->map(fn ($t, $w) => ['week' => $w] + $out($t))->values()->all(),
            'signup_to_first_game' => $buckets,
            'note' => 'Jugador nuevo = primera inscripción (sin contar las abandonadas en el lobby). «Volvió» = segunda inscripción dentro de 7 / 30 días; solo se evalúa a quienes ya cumplieron ese plazo.',
        ]);
    }

    private function pg() : \Illuminate\Database\Connection
    {
        return DB::connection('pgsql_trivia');
    }

    /**
     * Estadísticas por pregunta en el rango (respuestas, acierto, tiempo, opción más elegida, alertas).
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>} filas y ids de preguntas respondidas
     */
    private function questionRows(Carbon $from, Carbon $to) : array
    {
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

        return [$rows, $stats->keys()->map(fn ($k) => (string) $k)->all()];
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
