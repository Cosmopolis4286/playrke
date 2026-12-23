<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Bingo\Report;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Métricas de jugadores (LTV) y de compras rechazadas (venta perdida).
 *
 * Por sala (policy view de la sala) y global (solo games.manage, con rango de
 * fechas). Datos: bingo_room_users (amount_spent_usd, prize_won_usd,
 * first/last_purchase_at), users.first_purchase_at y bingo_purchase_attempts.
 * Solo se expone el username del jugador (nunca teléfono ni email).
 */
final class BingoPlayerMetricsController extends Controller
{
    private const TOP_ROOM = 20;
    private const TOP_GLOBAL = 50;

    /** GET /bingo/player-metrics — página del reporte global. */
    public function page() : Response
    {
        return Inertia::render('Games/Bingo/Report/PlayerMetrics', [
            'title' => 'Jugadores y ventas perdidas',
        ]);
    }

    /** GET /bingo/player-metrics-data?from=&to= — LTV y ventas perdidas globales. */
    public function globalData(Request $request) : JsonResponse
    {
        [$from, $to] = $this->range($request);

        $users = DB::table('bingo_room_users as ru')
            ->join('users as u', 'u.id', '=', 'ru.user_id')
            ->where('ru.amount_spent_usd', '>', 0)
            ->whereBetween('ru.last_purchase_at', [$from, $to])
            ->groupBy('ru.user_id', 'u.username', 'u.first_purchase_at')
            ->orderByDesc(DB::raw('SUM(ru.amount_spent_usd)'))
            ->limit(self::TOP_GLOBAL)
            ->get([
                'ru.user_id', 'u.username', 'u.first_purchase_at',
                DB::raw('COUNT(*) as rooms'),
                DB::raw('SUM(ru.cards_purchased) as cards'),
                DB::raw('SUM(ru.amount_spent_usd) as spent_usd'),
                DB::raw('SUM(ru.prize_won_usd) as prize_usd'),
                DB::raw('MAX(ru.last_purchase_at) as last_purchase_at'),
            ]);

        $totals = DB::table('bingo_room_users as ru')
            ->where('ru.amount_spent_usd', '>', 0)
            ->whereBetween('ru.last_purchase_at', [$from, $to])
            ->first([
                DB::raw('COUNT(DISTINCT ru.user_id) as players'),
                DB::raw('COALESCE(SUM(ru.amount_spent_usd), 0) as spent_usd'),
                DB::raw('COALESCE(SUM(ru.prize_won_usd), 0) as prize_usd'),
            ]);

        $players = (int) ($totals->players ?? 0);
        $spent = (float) ($totals->spent_usd ?? 0);
        $prize = (float) ($totals->prize_usd ?? 0);

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'summary' => [
                'players' => $players,
                'spent_usd' => round($spent, 2),
                'prize_usd' => round($prize, 2),
                'net_usd' => round($spent - $prize, 2),
                'avg_spent_usd' => $players > 0 ? round($spent / $players, 2) : 0.0,
            ],
            'top_players' => $users->map(fn ($r) => [
                'user_id' => (string) $r->user_id,
                'username' => $r->username,
                'rooms' => (int) $r->rooms,
                'cards' => (int) $r->cards,
                'spent_usd' => round((float) $r->spent_usd, 2),
                'prize_usd' => round((float) $r->prize_usd, 2),
                'net_usd' => round((float) $r->spent_usd - (float) $r->prize_usd, 2),
                'first_purchase_at' => $r->first_purchase_at,
                'last_purchase_at' => $r->last_purchase_at,
            ])->all(),
            'attempts' => $this->attemptsSummary(null, $from, $to),
            'funnel' => $this->funnelSummary(null, $from, $to),
            'rooms' => $this->roomsSummary($from, $to),
            'near_wins' => $this->nearWinsSummary(null, $from, $to),
            'payouts' => $this->payoutsSummary(null, $from, $to),
            'config_changes' => $this->configChangesSummary(null, $from, $to),
            'responsible_gaming' => $this->responsibleGamingSummary($from, $to),
            'channels' => $this->channelsSummary(null, $from, $to, true),
            'attempts_by_room' => DB::table('bingo_purchase_attempts as a')
                ->join('bingo_rooms as r', 'r.id', '=', 'a.room_id')
                ->whereBetween('a.created_at', [$from, $to])
                ->groupBy('a.room_id', 'r.uuid_code')
                ->orderByDesc(DB::raw('COUNT(*)'))
                ->limit(10)
                ->get(['a.room_id', 'r.uuid_code', DB::raw('COUNT(*) as attempts'), DB::raw('COUNT(DISTINCT a.user_id) as users')])
                ->map(fn ($r) => ['room_id' => (string) $r->room_id, 'room' => $r->uuid_code, 'attempts' => (int) $r->attempts, 'users' => (int) $r->users])
                ->all(),
        ]);
    }

    /** GET /bingo-rooms/{room}/purchase-attempts — compras rechazadas de la sala. */
    public function roomAttempts(BingoRoom $room) : JsonResponse
    {
        $this->authorize('view', $room);

        return response()->json($this->attemptsSummary((string) $room->id));
    }

    /** GET /bingo-rooms/{room}/funnel — embudo (visita → compra) y canal de compra de la sala. */
    public function roomFunnel(BingoRoom $room) : JsonResponse
    {
        $this->authorize('view', $room);

        return response()->json([
            'funnel' => $this->funnelSummary((string) $room->id),
            'channels' => $this->channelsSummary((string) $room->id),
        ]);
    }

    /** GET /bingo-rooms/{room}/near-wins — cuasi-ganadores (a 1 ficha de ganar) de la sala. */
    public function roomNearWins(BingoRoom $room) : JsonResponse
    {
        $this->authorize('view', $room);

        return response()->json($this->nearWinsSummary((string) $room->id));
    }

    /** GET /bingo-rooms/{room}/prize-payouts — tiempo hasta el pago de premios y premios pendientes. */
    public function roomPayouts(BingoRoom $room) : JsonResponse
    {
        $this->authorize('view', $room);

        return response()->json($this->payoutsSummary((string) $room->id));
    }

    /** GET /bingo-rooms/{room}/config-changes — bitácora de cambios de configuración (antes/después). */
    public function roomConfigChanges(BingoRoom $room) : JsonResponse
    {
        $this->authorize('view', $room);

        return response()->json($this->configChangesSummary((string) $room->id));
    }

    /** GET /bingo-rooms/{room}/players/metrics — LTV de los jugadores de la sala. */
    public function roomPlayers(BingoRoom $room) : JsonResponse
    {
        $this->authorize('view', $room);

        $roomId = (string) $room->id;
        $base = DB::table('bingo_room_users as ru')
            ->join('users as u', 'u.id', '=', 'ru.user_id')
            ->where('ru.room_id', $roomId)
            ->where('ru.cards_purchased', '>', 0);

        $agg = (clone $base)->first([
            DB::raw('COUNT(*) as players'),
            DB::raw('COALESCE(SUM(ru.amount_spent_usd), 0) as spent_usd'),
            DB::raw('COALESCE(SUM(ru.prize_won_usd), 0) as prize_usd'),
            // Nuevos: su primera compra en toda la plataforma fue en esta sala.
            DB::raw('SUM(CASE WHEN ru.first_purchase_at IS NOT NULL AND u.first_purchase_at = ru.first_purchase_at THEN 1 ELSE 0 END) as new_players'),
        ]);

        $players = (int) ($agg->players ?? 0);
        $spent = (float) ($agg->spent_usd ?? 0);
        $prize = (float) ($agg->prize_usd ?? 0);
        $new = (int) ($agg->new_players ?? 0);

        $top = (clone $base)->orderByDesc('ru.amount_spent_usd')->limit(self::TOP_ROOM)->get([
            'ru.user_id', 'u.username', 'ru.cards_purchased', 'ru.amount_spent_usd', 'ru.prize_won_usd',
            'ru.first_purchase_at', 'ru.last_purchase_at',
        ]);

        return response()->json([
            'summary' => [
                'players' => $players,
                'new_players' => $new,
                'returning_players' => max(0, $players - $new),
                'spent_usd' => round($spent, 2),
                'prize_usd' => round($prize, 2),
                'net_usd' => round($spent - $prize, 2),
                'avg_spent_usd' => $players > 0 ? round($spent / $players, 2) : 0.0,
            ],
            'top_players' => $top->map(fn ($r) => [
                'user_id' => (string) $r->user_id,
                'username' => $r->username,
                'cards' => (int) $r->cards_purchased,
                'spent_usd' => round((float) $r->amount_spent_usd, 2),
                'prize_usd' => round((float) $r->prize_won_usd, 2),
                'net_usd' => round((float) $r->amount_spent_usd - (float) $r->prize_won_usd, 2),
                'first_purchase_at' => $r->first_purchase_at,
                'last_purchase_at' => $r->last_purchase_at,
            ])->all(),
        ]);
    }

    /**
     * Compras rechazadas agrupadas por motivo, con cuántos jugadores distintos
     * y cuántos terminaron comprando después (recuperados). Sin importes: el
     * intento no guarda la moneda, así que sumarlos mezclaría monedas.
     */
    /**
     * Cuasi-ganadores: jugadores a 1 ficha de ganar cuando se declaró el ganador.
     * «Volvieron a comprar» = compraron en otra sala (o la misma) después de quedar cerca.
     */
    private function nearWinsSummary(?string $roomId, ?Carbon $from = null, ?Carbon $to = null) : array
    {
        $base = fn () => DB::table('bingo_round_near_winners as nw')
            ->when($roomId, fn ($q) => $q->where('nw.room_id', $roomId))
            ->when($from && $to, fn ($q) => $q->whereBetween('nw.created_at', [$from, $to]));

        $totals = $base()->first([
            DB::raw('COUNT(DISTINCT nw.round_id) as rounds'),
            DB::raw('COUNT(DISTINCT nw.user_id) as players'),
            DB::raw('COUNT(*) as events'),
            DB::raw('COALESCE(SUM(nw.cards_count), 0) as cards'),
            DB::raw('COALESCE(AVG(nw.balls_drawn), 0) as avg_balls'),
        ]);

        $boughtAgain = (int) $base()
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('bingo_room_users as ru')
                ->whereColumn('ru.user_id', 'nw.user_id')
                ->whereColumn('ru.last_purchase_at', '>', 'nw.created_at'))
            ->distinct()
            ->count('nw.user_id');

        $players = (int) ($totals->players ?? 0);

        $top = $base()
            ->join('users as u', 'u.id', '=', 'nw.user_id')
            ->groupBy('nw.user_id', 'u.username')
            ->orderByDesc(DB::raw('COUNT(*)'))
            ->limit($roomId ? self::TOP_ROOM : self::TOP_GLOBAL)
            ->get(['u.username', DB::raw('COUNT(*) as rounds'), DB::raw('SUM(nw.cards_count) as cards'), DB::raw('MAX(nw.created_at) as last_at')]);

        return [
            'rounds' => (int) ($totals->rounds ?? 0),
            'players' => $players,
            'events' => (int) ($totals->events ?? 0),
            'cards' => (int) ($totals->cards ?? 0),
            'avg_balls_drawn' => round((float) ($totals->avg_balls ?? 0), 1),
            'bought_again' => $boughtAgain,
            'bought_again_pct' => $players > 0 ? round($boughtAgain / $players * 100, 1) : 0.0,
            'top_players' => $top->map(fn ($r) => [
                'username' => $r->username,
                'rounds' => (int) $r->rounds,
                'cards' => (int) $r->cards,
                'last_at' => $r->last_at,
            ])->all(),
        ];
    }

    /**
     * Juego responsable: jugadores con límite/autoexclusión vigentes y cuántas compras
     * se frenaron por esos límites en el rango (también salen en «Compras rechazadas»).
     */
    private function responsibleGamingSummary(Carbon $from, Carbon $to) : array
    {
        $limits = DB::table('player_gaming_limits')->first([
            DB::raw('COUNT(*) as players'),
            DB::raw('COALESCE(SUM(daily_limit_usd IS NOT NULL), 0) as daily'),
            DB::raw('COALESCE(SUM(weekly_limit_usd IS NOT NULL), 0) as weekly'),
            DB::raw('COALESCE(SUM(monthly_limit_usd IS NOT NULL), 0) as monthly'),
            DB::raw('COALESCE(SUM(self_excluded_until > NOW()), 0) as excluded_now'),
            DB::raw('COALESCE(SUM(self_excluded_at BETWEEN ' . DB::getPdo()->quote($from->toDateTimeString()) . ' AND ' . DB::getPdo()->quote($to->toDateTimeString()) . '), 0) as excluded_in_range'),
        ]);

        $blocked = DB::table('bingo_purchase_attempts')
            ->whereIn('error_code', ['BINGO_SPENDING_LIMIT_EXCEEDED', 'BINGO_SELF_EXCLUDED'])
            ->whereBetween('created_at', [$from, $to])
            ->groupBy('error_code')
            ->pluck(DB::raw('COUNT(*)'), 'error_code');

        return [
            'players_with_limits' => (int) ($limits->players ?? 0),
            'with_daily' => (int) ($limits->daily ?? 0),
            'with_weekly' => (int) ($limits->weekly ?? 0),
            'with_monthly' => (int) ($limits->monthly ?? 0),
            'self_excluded_now' => (int) ($limits->excluded_now ?? 0),
            'self_excluded_in_range' => (int) ($limits->excluded_in_range ?? 0),
            'blocked_by_limit' => (int) ($blocked['BINGO_SPENDING_LIMIT_EXCEEDED'] ?? 0),
            'blocked_by_exclusion' => (int) ($blocked['BINGO_SELF_EXCLUDED'] ?? 0),
        ];
    }

    /**
     * Cambios de configuración de la sala (auditoría `config_changed`): quién, cuándo y
     * los valores antes/después. «Tras ventas» = se editó con cartones ya vendidos.
     */
    private function configChangesSummary(?string $roomId, ?Carbon $from = null, ?Carbon $to = null) : array
    {
        $base = fn () => DB::table('bingo_room_audits as a')
            ->where('a.event', 'config_changed')
            ->when($roomId, fn ($q) => $q->where('a.room_id', $roomId))
            ->when($from && $to, fn ($q) => $q->whereBetween('a.created_at', [$from, $to]));

        $rows = $base()
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->orderByDesc('a.created_at')
            ->limit($roomId ? 50 : 20)
            ->get(['a.id', 'a.room_id', 'a.actor_role', 'a.metadata', 'a.created_at', 'u.username']);

        $afterSales = 0;
        $items = $rows->map(function ($r) use (&$afterSales) {
            $meta = is_string($r->metadata) ? (json_decode($r->metadata, true) ?: []) : [];
            $hadSales = (bool) ($meta['had_sales'] ?? false);
            $afterSales += $hadSales ? 1 : 0;

            return [
                'id' => (string) $r->id,
                'room_id' => (string) $r->room_id,
                'username' => $r->username,
                'actor_role' => $r->actor_role,
                'had_sales' => $hadSales,
                'created_at' => $r->created_at,
                'changes' => collect($meta['changes'] ?? [])
                    ->map(fn ($c, $field) => ['field' => $field, 'from' => $c['from'] ?? null, 'to' => $c['to'] ?? null])
                    ->values()
                    ->all(),
            ];
        })->all();

        $total = $base()->count();

        return [
            'total' => $total,
            'rooms' => (int) $base()->distinct()->count('a.room_id'),
            'after_sales' => $roomId ? $afterSales : (int) $base()->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(a.metadata, '$.had_sales')) = 'true'")->count(),
            'items' => $items,
        ];
    }

    /**
     * Pago de premios: segundos desde que se declara el premio hasta que se acredita
     * (claimed_at − created_at), estados y los premios sin pagar más antiguos.
     */
    private function payoutsSummary(?string $roomId, ?Carbon $from = null, ?Carbon $to = null) : array
    {
        $base = fn () => DB::table('bingo_card_prizes as p')
            ->whereNull('p.deleted_at')
            ->when($roomId, fn ($q) => $q->where('p.room_id', $roomId))
            ->when($from && $to, fn ($q) => $q->whereBetween('p.created_at', [$from, $to]));

        $byStatus = $base()->groupBy('p.prize_status')->pluck(DB::raw('COUNT(*)'), 'p.prize_status')->all();

        $paid = $base()->where('p.prize_status', 'claimed')->whereNotNull('p.claimed_at')->first([
            DB::raw('COUNT(*) as prizes'),
            DB::raw('COALESCE(AVG(TIMESTAMPDIFF(SECOND, p.created_at, p.claimed_at)), 0) as avg_s'),
            DB::raw('COALESCE(MAX(TIMESTAMPDIFF(SECOND, p.created_at, p.claimed_at)), 0) as max_s'),
            DB::raw('COALESCE(SUM(p.usd_amount), 0) as usd'),
        ]);

        $unpaid = $base()
            ->leftJoin('bingo_room_users as ru', 'ru.id', '=', 'p.room_user_id')
            ->leftJoin('users as u', 'u.id', '=', 'ru.user_id')
            ->whereIn('p.prize_status', ['waiting', 'processing', 'suspended', 'disputed'])
            ->orderBy('p.created_at')
            ->limit(10)
            ->get(['p.id', 'p.prize_status', 'p.usd_amount', 'p.created_at', 'u.username',
                DB::raw('TIMESTAMPDIFF(SECOND, p.created_at, NOW()) as age_s')]);

        $statuses = ['waiting', 'processing', 'claimed', 'suspended', 'disputed', 'cancelled'];

        return [
            'by_status' => collect($statuses)->mapWithKeys(fn ($s) => [$s => (int) ($byStatus[$s] ?? 0)])->all(),
            'paid_prizes' => (int) ($paid->prizes ?? 0),
            'paid_usd' => round((float) ($paid->usd ?? 0), 2),
            'avg_seconds_to_pay' => (int) round((float) ($paid->avg_s ?? 0)),
            'max_seconds_to_pay' => (int) ($paid->max_s ?? 0),
            'unpaid_oldest' => $unpaid->map(fn ($r) => [
                'prize_id' => (string) $r->id,
                'username' => $r->username,
                'status' => $r->prize_status,
                'usd_amount' => round((float) $r->usd_amount, 2),
                'created_at' => $r->created_at,
                'age_seconds' => (int) $r->age_s,
            ])->all(),
        ];
    }

    private function attemptsSummary(?string $roomId, ?Carbon $from = null, ?Carbon $to = null) : array
    {
        $query = DB::table('bingo_purchase_attempts as a');
        if ($roomId !== null) {
            $query->where('a.room_id', $roomId);
        }
        if ($from !== null && $to !== null) {
            $query->whereBetween('a.created_at', [$from, $to]);
        }

        $rows = (clone $query)
            ->groupBy('a.error_code')
            ->orderByDesc(DB::raw('COUNT(*)'))
            ->get(['a.error_code', DB::raw('COUNT(*) as attempts'), DB::raw('COUNT(DISTINCT a.user_id) as users'), DB::raw('MAX(a.created_at) as last_at')]);

        $total = (int) $rows->sum('attempts');

        // Recuperados: jugadores con rechazo que luego tienen compra en esa sala.
        $recovered = (clone $query)
            ->join('bingo_room_users as ru', function ($j) {
                $j->on('ru.room_id', '=', 'a.room_id')->on('ru.user_id', '=', 'a.user_id');
            })
            ->where('ru.cards_purchased', '>', 0)
            ->whereColumn('ru.last_purchase_at', '>=', 'a.created_at')
            ->distinct()
            ->count(DB::raw("CONCAT(a.room_id, '-', a.user_id)"));

        $usersTotal = (clone $query)->distinct()->count('a.user_id');

        return [
            'total' => $total,
            'users' => $usersTotal,
            'recovered_users' => (int) $recovered,
            'by_code' => $rows->map(fn ($r) => [
                'error_code' => $r->error_code,
                'attempts' => (int) $r->attempts,
                'users' => (int) $r->users,
                'pct' => $total > 0 ? round((int) $r->attempts / $total * 100, 1) : 0.0,
                'last_at' => $r->last_at,
            ])->all(),
        ];
    }

    /**
     * Resumen de las salas cerradas en el rango (snapshot de bingo_room_stats):
     * ocupación media, ticket, bono, reembolsos, recargos y el sorteo En Vivo.
     */
    private function roomsSummary(Carbon $from, Carbon $to) : array
    {
        $r = DB::table('bingo_room_stats')
            ->whereBetween('calculated_at', [$from, $to])
            ->first([
                DB::raw('COUNT(*) as rooms'),
                DB::raw('AVG(occupancy_pct) as avg_occupancy_pct'),
                DB::raw('AVG(avg_ticket_usd) as avg_ticket_usd'),
                DB::raw('COALESCE(SUM(bonus_used_usd), 0) as bonus_used_usd'),
                DB::raw('COALESCE(SUM(refunded_usd), 0) as refunded_usd'),
                DB::raw('COALESCE(SUM(surcharge_usd), 0) as surcharge_usd'),
                DB::raw('COALESCE(SUM(new_players), 0) as new_players'),
                DB::raw('COALESCE(SUM(returning_players), 0) as returning_players'),
                DB::raw('SUM(CASE WHEN host_balls > 0 THEN 1 ELSE 0 END) as live_rooms'),
                DB::raw('COALESCE(SUM(host_balls), 0) as host_balls'),
                DB::raw('COALESCE(SUM(total_chips_drawn), 0) as total_chips'),
                DB::raw('COALESCE(SUM(pauses_count), 0) as pauses_count'),
                DB::raw('COALESCE(SUM(paused_seconds), 0) as paused_seconds'),
                DB::raw('COALESCE(SUM(announcements_count), 0) as announcements_count'),
                DB::raw('COALESCE(SUM(undone_balls), 0) as undone_balls'),
            ]);

        return [
            'rooms' => (int) ($r->rooms ?? 0),
            'avg_occupancy_pct' => $r?->avg_occupancy_pct !== null ? round((float) $r->avg_occupancy_pct, 1) : null,
            'avg_ticket_usd' => round((float) ($r->avg_ticket_usd ?? 0), 2),
            'bonus_used_usd' => round((float) ($r->bonus_used_usd ?? 0), 2),
            'refunded_usd' => round((float) ($r->refunded_usd ?? 0), 2),
            'surcharge_usd' => round((float) ($r->surcharge_usd ?? 0), 2),
            'new_players' => (int) ($r->new_players ?? 0),
            'returning_players' => (int) ($r->returning_players ?? 0),
            'live_rooms' => (int) ($r->live_rooms ?? 0),
            'host_balls' => (int) ($r->host_balls ?? 0),
            'total_chips' => (int) ($r->total_chips ?? 0),
            'pauses_count' => (int) ($r->pauses_count ?? 0),
            'paused_seconds' => (int) ($r->paused_seconds ?? 0),
            'announcements_count' => (int) ($r->announcements_count ?? 0),
            'undone_balls' => (int) ($r->undone_balls ?? 0),
        ];
    }

    /**
     * Embudo: jugadores que vieron la sala (lobby) y cuántos compraron, por origen
     * y con el tiempo medio hasta la primera compra. La conversión se mide contra
     * bingo_room_users; solo cuenta visitas desde que se registran.
     */
    private function funnelSummary(?string $roomId, ?Carbon $from = null, ?Carbon $to = null) : array
    {
        $base = DB::table('bingo_room_visits as v')
            ->leftJoin('bingo_room_users as ru', function ($j) {
                $j->on('ru.room_id', '=', 'v.room_id')->on('ru.user_id', '=', 'v.user_id')->where('ru.cards_purchased', '>', 0);
            });
        if ($roomId !== null) {
            $base->where('v.room_id', $roomId);
        }
        if ($from !== null && $to !== null) {
            $base->whereBetween('v.first_seen_at', [$from, $to]);
        }

        $bySource = (clone $base)
            ->groupBy('v.source')
            ->orderByDesc(DB::raw('COUNT(*)'))
            ->get(['v.source', DB::raw('COUNT(*) as visitors'), DB::raw('SUM(CASE WHEN ru.id IS NOT NULL THEN 1 ELSE 0 END) as buyers')]);

        $visitors = (int) $bySource->sum('visitors');
        $buyers = (int) $bySource->sum('buyers');

        $minutes = (clone $base)
            ->whereNotNull('ru.first_purchase_at')
            ->whereColumn('ru.first_purchase_at', '>=', 'v.first_seen_at')
            ->value(DB::raw('AVG(TIMESTAMPDIFF(MINUTE, v.first_seen_at, ru.first_purchase_at))'));

        return [
            'visitors' => $visitors,
            'buyers' => $buyers,
            'not_bought' => max(0, $visitors - $buyers),
            'conversion_pct' => $visitors > 0 ? round($buyers / $visitors * 100, 1) : 0.0,
            'avg_minutes_to_purchase' => $minutes !== null ? round((float) $minutes, 1) : null,
            'by_source' => $bySource->map(fn ($r) => [
                'source' => $r->source,
                'visitors' => (int) $r->visitors,
                'buyers' => (int) $r->buyers,
                'conversion_pct' => (int) $r->visitors > 0 ? round((int) $r->buyers / (int) $r->visitors * 100, 1) : 0.0,
            ])->all(),
        ];
    }

    /**
     * Canal de compra (web, mobile, pos) de los lotes vigentes, en USD, y IPs
     * compartidas por 3+ jugadores distintos (señal de antifraude). El detalle de
     * IPs (enmascaradas) solo se entrega al reporte global.
     */
    private function channelsSummary(?string $roomId, ?Carbon $from = null, ?Carbon $to = null, bool $withIps = false) : array
    {
        $lots = DB::table('bingo_card_lots as l')->where('l.status', 'ACTIVE')->where('l.exchange_rate', '>', 0);
        if ($roomId !== null) {
            $lots->where('l.room_id', $roomId);
        }
        if ($from !== null && $to !== null) {
            $lots->whereBetween('l.created_at', [$from, $to]);
        }

        $rows = (clone $lots)
            ->groupBy(DB::raw("COALESCE(l.channel, 'unknown')"))
            ->orderByDesc(DB::raw('SUM(l.sale_amount / l.exchange_rate)'))
            ->get([
                DB::raw("COALESCE(l.channel, 'unknown') as channel"),
                DB::raw('COUNT(*) as lots'),
                DB::raw('SUM(l.card_count) as cards'),
                DB::raw('SUM(l.sale_amount / l.exchange_rate) as amount_usd'),
            ]);

        $totalUsd = (float) $rows->sum('amount_usd');

        $shared = (clone $lots)
            ->whereNotNull('l.purchase_ip')
            ->groupBy('l.purchase_ip')
            ->havingRaw('COUNT(DISTINCT l.user_id) >= 3')
            ->orderByDesc(DB::raw('COUNT(DISTINCT l.user_id)'))
            ->get(['l.purchase_ip', DB::raw('COUNT(DISTINCT l.user_id) as users'), DB::raw('COUNT(*) as lots')]);

        return [
            'by_channel' => $rows->map(fn ($r) => [
                'channel' => $r->channel,
                'lots' => (int) $r->lots,
                'cards' => (int) $r->cards,
                'amount_usd' => round((float) $r->amount_usd, 2),
                'pct' => $totalUsd > 0 ? round((float) $r->amount_usd / $totalUsd * 100, 1) : 0.0,
            ])->all(),
            'shared_ips' => $shared->count(),
            'shared_ip_detail' => $withIps
                ? $shared->take(10)->map(fn ($r) => ['ip' => $this->maskIp((string) $r->purchase_ip), 'users' => (int) $r->users, 'lots' => (int) $r->lots])->values()->all()
                : [],
        ];
    }

    /** Oculta el último tramo de la IP (a.b.c.x / grupos IPv6 finales). */
    private function maskIp(string $ip) : string
    {
        if (str_contains($ip, ':')) {
            $parts = explode(':', $ip);

            return implode(':', array_slice($parts, 0, 3)) . ':…';
        }

        $parts = explode('.', $ip);

        return count($parts) === 4 ? "{$parts[0]}.{$parts[1]}.{$parts[2]}.x" : $ip;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request) : array
    {
        $data = $request->validate([
            'from' => 'sometimes|nullable|date',
            'to' => 'sometimes|nullable|date|after_or_equal:from',
        ]);

        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return [$from, $to];
    }
}
