<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Models\Currency;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Métricas de Trivia PvP para el panel: cuánto se busca, cuánto tarda en armarse una mesa, qué mesas se juegan, cuánto
 * dinero mueve y cuánta comisión deja, y señales de abuso en esas partidas. Solo conteos e importes agregados: nunca
 * identidades de jugadores.
 */
final class TriviaPvpMetricsService
{
    /** @return array<string, mixed> */
    public function report(CarbonInterface $from, CarbonInterface $to) : array
    {
        $pg = DB::connection('pgsql_trivia');
        $tickets = fn () => $pg->table('trivia_pvp_tickets')->whereBetween('created_at', [$from, $to]);

        $byStatus = $tickets()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $matched = (int) ($byStatus['matched'] ?? 0);
        $unmatched = (int) (($byStatus['expired'] ?? 0) + ($byStatus['cancelled'] ?? 0) + ($byStatus['failed'] ?? 0));
        $wait = $tickets()->where('status', 'matched')->selectRaw('AVG(EXTRACT(EPOCH FROM (matched_at - created_at))) as avg_s, PERCENTILE_CONT(0.9) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (matched_at - created_at))) as p90_s')->first();

        $symbols = Currency::query()->pluck('iso_code', 'id');
        $money = $pg->table('trivia_participants as p')
            ->join('trivia_rooms as r', 'r.id', '=', 'p.room_id')
            ->whereRaw("(r.settings->>'pvp') = 'true'")->where('r.status', 'closed')->whereNull('p.deleted_at')
            ->where('p.paid_amount', '>', 0)->whereBetween('r.ended_at', [$from, $to])
            ->groupBy('r.prize_currency_id')
            ->get(['r.prize_currency_id as currency_id', DB::raw('COUNT(DISTINCT r.id) as tables'), DB::raw('SUM(p.paid_amount) as collected'), DB::raw('COALESCE(SUM(p.prize_won), 0) as paid_out')]);

        // Las banderas viven en MySQL y las partidas en Postgres: no hay subconsulta entre bases, se cargan los ids.
        $pvpGameIds = $pg->table('trivia_games as g')->join('trivia_rooms as r', 'r.id', '=', 'g.room_id')
            ->whereRaw("(r.settings->>'pvp') = 'true'")->whereBetween('g.created_at', [$from->copy()->subDay(), $to])->pluck('g.id')->all();
        $abuse = $pvpGameIds === [] ? collect() : DB::table('anti_cheat_flags')->where('game_slug', 'trivia')->whereBetween('created_at', [$from, $to])
            ->whereIn('game_id', $pvpGameIds)
            ->groupBy('signal_type')->selectRaw('signal_type, COUNT(*) as flags, COUNT(DISTINCT user_id) as users')->get();

        return [
            'enabled' => app(TriviaPvpOptions::class)->enabled(),
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'searching_now' => (int) $pg->table('trivia_pvp_tickets')->where('status', 'searching')->where('expires_at', '>', now())->count(),
            'tickets' => [
                'total' => (int) $byStatus->sum(),
                'matched' => $matched,
                'expired' => (int) ($byStatus['expired'] ?? 0),
                'cancelled' => (int) ($byStatus['cancelled'] ?? 0),
                'failed' => (int) ($byStatus['failed'] ?? 0),
                // Jugadores que jugaron en un reto por código entre amigos (incluidos en 'matched').
                'challenge_matched' => (int) $tickets()->where('status', 'matched')->whereNotNull('challenge_code')->count(),
                // De cada 100 que buscaron y terminaron su búsqueda, cuántos jugaron.
                'fill_pct' => ($matched + $unmatched) > 0 ? round($matched / ($matched + $unmatched) * 100, 1) : null,
            ],
            'wait_seconds' => ['avg' => $wait?->avg_s !== null ? round((float) $wait->avg_s, 1) : null, 'p90' => $wait?->p90_s !== null ? round((float) $wait->p90_s, 1) : null],
            'fail_reasons' => $tickets()->where('status', 'failed')->selectRaw('fail_reason, COUNT(*) as n')->groupBy('fail_reason')->pluck('n', 'fail_reason')->map(fn ($n) => (int) $n)->all(),
            'by_size' => $tickets()->where('status', 'matched')->selectRaw('size, COUNT(*) as players')->groupBy('size')->orderBy('size')->get()
                ->map(fn ($r) => ['size' => (int) $r->size, 'players' => (int) $r->players, 'tables' => intdiv((int) $r->players, max(1, (int) $r->size))])->all(),
            'money' => $money->map(function($r) use ($symbols) {
                $collected = round((float) $r->collected, 2);
                $paid = round((float) $r->paid_out, 2);

                return [
                    'currency' => (string) ($symbols[$r->currency_id] ?? $r->currency_id),
                    'tables' => (int) $r->tables,
                    'collected' => $collected,
                    'paid_out' => $paid,
                    // Lo cobrado que no se pagó: comisión de la casa (más premios sin reclamar si los hubiera).
                    'house' => round($collected - $paid, 2),
                ];
            })->all(),
            'abuse' => $abuse->map(fn ($r) => ['signal' => $r->signal_type, 'flags' => (int) $r->flags, 'users' => (int) $r->users])->all(),
        ];
    }
}
