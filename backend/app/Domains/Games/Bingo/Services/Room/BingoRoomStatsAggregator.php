<?php

declare(strict_types=1);

namespace App\Domains\Games\Bingo\Services\Room;

use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomStat;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use Illuminate\Support\Facades\DB;

/**
 * Calcula y persiste las estadísticas finales de una sala de bingo.
 *
 * Se invoca al cerrar la sala (FINISHED/CANCELLED) para generar un snapshot
 * inmutable de los KPIs de la partida, útil para reportes y auditoría.
 */
final class BingoRoomStatsAggregator
{
    /**
     * Calcula y guarda (upsert) las estadísticas de una sala.
     */
    public function aggregate(BingoRoom $room) : BingoRoomStat
    {
        $roomId = (string) $room->id;

        $counts = app(\App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomMetricsSynchronizer::class)
            ->synchronize($roomId);
        $room->refresh();

        // Lotes + cartones + ingresos — una sola query agregada
        $lotStats = BingoCardLot::where('room_id', $roomId)
            ->selectRaw('
                COUNT(*) as total_lots,
                COALESCE(SUM(card_count), 0) as total_cards,
                COALESCE(SUM(sale_amount), 0) as total_revenue
            ')
            ->first();

        // Fichas cantadas en total
        $totalChipsDrawn = BingoDraw::where('room_id', $roomId)->count();

        // Rondas: una query con COUNT condicional para total y ganadoras
        $roundStats = BingoRound::where('room_id', $roomId)
            ->withCount('winners')
            ->get(['id', 'status']);

        $totalRounds = $roundStats->count();
        $winningRounds = $roundStats->filter(fn ($r) => ($r->winners_count ?? 0) > 0)->count();

        // Duración del sorteo: MIN/MAX atómico — evita race condition entre dos queries separadas
        $drawTimes = BingoDraw::where('room_id', $roomId)
            ->selectRaw('MIN(created_at) as first_draw, MAX(created_at) as last_draw')
            ->first();

        $drawDuration = null;
        if ($drawTimes?->first_draw && $drawTimes->last_draw) {
            $drawDuration = (int) \Carbon\Carbon::parse($drawTimes->first_draw)
                ->diffInSeconds(\Carbon\Carbon::parse($drawTimes->last_draw));
        }

        $sales = $this->salesMetrics($roomId, (int) $counts['total_cards'], $room);
        $live = $this->liveMetrics($roomId, $drawTimes?->last_draw);

        $stat = BingoRoomStat::updateOrCreate(
            ['room_id' => $roomId],
            [
                'total_lots' => (int) ($lotStats?->total_lots ?? 0),
                'total_cards' => $counts['total_cards'],
                'total_players' => $counts['total_players'],
                'total_revenue' => (float) ($lotStats?->total_revenue ?? 0),
                'total_revenue_usd' => (float) ($room->metrics_by_currency
                    ? array_sum(array_column((array) $room->metrics_by_currency, 'revenue_usd'))
                    : 0),
                'prize_pool_final' => (float) ($room->prize_pool ?? 0),
                'total_chips_drawn' => $totalChipsDrawn,
                'total_rounds' => $totalRounds,
                'winning_rounds' => $winningRounds,
                'draw_duration_seconds' => $drawDuration,
                'calculated_at' => now(),
            ] + $sales + $live,
        );

        return $stat;
    }

    /**
     * Ocupación, compradores (nuevos/recurrentes), ticket, bono, reembolsos y
     * recargos. Montos en USD con la tasa de cada lote.
     *
     * @return array<string, int|float|null>
     */
    private function salesMetrics(string $roomId, int $totalCards, BingoRoom $room) : array
    {
        $room->loadMissing('config');
        $capacity = $room->config?->max_cards_to_start;

        $lots = DB::table('bingo_card_lots')->where('room_id', $roomId)->where('exchange_rate', '>', 0);

        $active = (clone $lots)->where('status', 'ACTIVE')->first([
            DB::raw('COUNT(*) as lots'),
            DB::raw('COALESCE(SUM(sale_amount / exchange_rate), 0) as revenue_usd'),
            DB::raw('COALESCE(SUM(bonus_amount / exchange_rate), 0) as bonus_usd'),
            DB::raw('COALESCE(SUM((custom_surcharge_amount + special_surcharge_amount) / exchange_rate), 0) as surcharge_usd'),
        ]);
        $refunded = (float) ((clone $lots)->where('status', 'REFUNDED')->value(DB::raw('COALESCE(SUM(sale_amount / exchange_rate), 0)')) ?? 0);

        $buyers = DB::table('bingo_room_users as ru')
            ->join('users as u', 'u.id', '=', 'ru.user_id')
            ->where('ru.room_id', $roomId)
            ->where('ru.cards_purchased', '>', 0)
            ->first([
                DB::raw('COUNT(*) as buyers'),
                DB::raw('SUM(CASE WHEN ru.first_purchase_at IS NOT NULL AND u.first_purchase_at = ru.first_purchase_at THEN 1 ELSE 0 END) as new_players'),
            ]);

        $nBuyers = (int) ($buyers->buyers ?? 0);
        $new = (int) ($buyers->new_players ?? 0);
        $lotCount = (int) ($active->lots ?? 0);

        return [
            'capacity_cards' => $capacity !== null ? (int) $capacity : null,
            'occupancy_pct' => $capacity ? round($totalCards / (int) $capacity * 100, 2) : null,
            'buyers' => $nBuyers,
            'new_players' => $new,
            'returning_players' => max(0, $nBuyers - $new),
            'avg_ticket_usd' => $lotCount > 0 ? round((float) $active->revenue_usd / $lotCount, 3) : 0.0,
            'bonus_used_usd' => round((float) ($active->bonus_usd ?? 0), 3),
            'refunded_usd' => round($refunded, 3),
            'surcharge_usd' => round((float) ($active->surcharge_usd ?? 0), 3),
        ];
    }

    /**
     * Sorteo En Vivo a partir de la auditoría de la sala: bolas a mano, pausas
     * (con su duración emparejando pausa→reanudación), avisos. Una pausa sin
     * reanudar se cierra en la última bola cantada.
     *
     * @return array<string, int>
     */
    private function liveMetrics(string $roomId, mixed $lastDrawAt) : array
    {
        $events = DB::table('bingo_room_audits')
            ->where('room_id', $roomId)
            ->whereIn('event', ['presenter_ball', 'presenter_paused', 'presenter_resumed', 'presenter_announce', 'presenter_undo'])
            ->orderBy('created_at')->orderBy('id')
            ->get(['event', 'created_at']);

        $pausedSeconds = 0;
        $pauseStart = null;
        foreach ($events as $e) {
            if ($e->event === 'presenter_paused' && $pauseStart === null) {
                $pauseStart = \Carbon\Carbon::parse($e->created_at);
            } elseif ($e->event === 'presenter_resumed' && $pauseStart !== null) {
                $pausedSeconds += max(0, (int) $pauseStart->diffInSeconds(\Carbon\Carbon::parse($e->created_at)));
                $pauseStart = null;
            }
        }
        if ($pauseStart !== null && $lastDrawAt) {
            $pausedSeconds += max(0, (int) $pauseStart->diffInSeconds(\Carbon\Carbon::parse($lastDrawAt)));
        }

        return [
            'host_balls' => $events->where('event', 'presenter_ball')->count(),
            'pauses_count' => $events->where('event', 'presenter_paused')->count(),
            'paused_seconds' => $pausedSeconds,
            'announcements_count' => $events->where('event', 'presenter_announce')->count(),
            'undone_balls' => $events->where('event', 'presenter_undo')->count(),
        ];
    }
}
