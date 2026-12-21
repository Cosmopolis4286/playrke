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
