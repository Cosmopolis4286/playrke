<?php

declare(strict_types=1);

namespace App\Http\Controllers\Games\Bingo\Room;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class BingoRoomCustomCardStatsController extends Controller
{
    /**
     * GET /bingo-rooms/{room}/cards/custom-stats
     *
     * Devuelve estadísticas de cartones personalizados para la sala:
     *  - total:          total de cartones activos/históricos en la sala
     *  - custom:         cuántos son is_custom_card = true
     *  - custom_pct:     porcentaje (0–100, 2 decimales)
     *  - custom_winners: cuántos premios fueron ganados con cartones personalizados
     *  - special / special_pct: cartones especiales (dorados)
     *  - moved_free_space: personalizados que movieron la libre
     *  - *_surcharge_usd: recargos cobrados (lotes ACTIVE, convertidos a USD con la tasa de cada lote)
     */
    public function __invoke(BingoRoom $room) : JsonResponse
    {
        $this->authorize('view', $room);

        $roomId = (string) $room->id;

        $counts = BingoCard::where('room_id', $roomId)
            ->select([
                DB::raw('COUNT(*) as total'),
                DB::raw('SUM(CASE WHEN is_custom_card = 1 THEN 1 ELSE 0 END) as custom'),
                DB::raw('SUM(CASE WHEN is_special = 1 THEN 1 ELSE 0 END) as special'),
            ])
            ->first();

        $total = (int) ($counts->total ?? 0);
        $custom = (int) ($counts->custom ?? 0);

        $special = (int) ($counts->special ?? 0);

        // Recargos y cantidades del detalle por lote (solo ventas vigentes).
        $lots = BingoCardLot::where('room_id', $roomId)
            ->where('status', 'ACTIVE')
            ->select([
                DB::raw('COALESCE(SUM(moved_free_space_count), 0) as moved'),
                DB::raw('COALESCE(SUM(custom_surcharge_amount / exchange_rate), 0) as custom_usd'),
                DB::raw('COALESCE(SUM(special_surcharge_amount / exchange_rate), 0) as special_usd'),
            ])
            ->first();
        $customUsd = round((float) ($lots->custom_usd ?? 0), 2);
        $specialUsd = round((float) ($lots->special_usd ?? 0), 2);

        $customWinners = BingoCardPrize::where('room_id', $roomId)
            ->whereHas('winningCard', fn ($q) => $q->where('is_custom_card', true))
            ->count();

        return response()->json([
            'total' => $total,
            'custom' => $custom,
            'custom_pct' => $total > 0 ? round($custom / $total * 100, 2) : 0.0,
            'custom_winners' => $customWinners,
            'special' => $special,
            'special_pct' => $total > 0 ? round($special / $total * 100, 2) : 0.0,
            'moved_free_space' => (int) ($lots->moved ?? 0),
            'custom_surcharge_usd' => $customUsd,
            'special_surcharge_usd' => $specialUsd,
            'surcharge_total_usd' => round($customUsd + $specialUsd, 2),
        ]);
    }
}
