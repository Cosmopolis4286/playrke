<?php

namespace App\Domains\Games\Bingo\Services\Room;

use App\Domains\Games\Bingo\Models\Room\BingoRoomVisit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registra la visita de un jugador al lobby de una sala (embudo). Best-effort:
 * un fallo nunca impide cargar la página.
 */
final class BingoRoomVisitRecorder
{
    public function record(string $roomId, string $userId, ?string $source) : void
    {
        try {
            $now = now();

            $visit = BingoRoomVisit::firstOrCreate(
                ['room_id' => $roomId, 'user_id' => $userId],
                ['source' => BingoRoomVisit::normalizeSource($source), 'visits_count' => 1, 'first_seen_at' => $now, 'last_seen_at' => $now],
            );

            if (! $visit->wasRecentlyCreated) {
                BingoRoomVisit::whereKey($visit->id)->update([
                    'visits_count' => DB::raw('visits_count + 1'),
                    'last_seen_at' => $now,
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('No se pudo registrar la visita a la sala', ['room_id' => $roomId, 'error' => $e->getMessage()]);
        }
    }
}
