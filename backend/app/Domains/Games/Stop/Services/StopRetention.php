<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopAnswerReport;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Retención de datos de Stop. Las salas terminadas o canceladas con más de N días se borran
 * de verdad (partidas, jugadores, rondas y respuestas se van en cascada por las claves
 * foráneas); también las palabras pendientes que nadie votó en M días. El diccionario
 * aprobado o rechazado y los votos de palabras vivas no se tocan.
 */
final class StopRetention
{
    /**
     * @return array{rooms: int, pending_words: int}
     */
    public function prune(?CarbonInterface $now = null, bool $dryRun = false) : array
    {
        $now ??= now();
        $chunk = max(1, (int) config('stop.retention.chunk'));

        $rooms = StopRoom::withTrashed()
            ->whereIn('status', [StopGameStatus::FINISHED->value, StopGameStatus::CANCELLED->value])
            ->where('updated_at', '<', $now->copy()->subDays((int) config('stop.retention.games_days')))
            ->orderBy('id')->limit($chunk);

        $words = StopWord::withTrashed()
            ->where('status', 'pending')->where('approvals_count', 0)->where('rejections_count', 0)
            ->where('created_at', '<', $now->copy()->subDays((int) config('stop.retention.pending_words_days')))
            ->orderBy('id')->limit($chunk);

        if ($dryRun) {
            // pluck y no count(): el agregado ignoraría el límite del lote.
            return ['rooms' => $rooms->pluck('id')->count(), 'pending_words' => $words->pluck('id')->count()];
        }

        // Borrado real (forceDelete): estas tablas usan borrado lógico y no se quiere acumular filas.
        $roomIds = $rooms->pluck('id')->all();
        $wordIds = $words->pluck('id')->all();

        return DB::transaction(fn () : array => [
            'rooms' => $roomIds === [] ? 0 : $this->deleteRooms($roomIds),
            'pending_words' => $wordIds === [] ? 0 : StopWord::withTrashed()->whereIn('id', $wordIds)->forceDelete(),
        ]);
    }

    /**
     * Borra las salas y todo lo que cuelga de ellas, de abajo hacia arriba y con subconsultas
     * (una sala puede tener miles de respuestas). No depende de que la base haga el borrado en cascada.
     *
     * @param list<int|string> $roomIds
     */
    private function deleteRooms(array $roomIds) : int
    {
        $games = StopGame::withTrashed()->whereIn('room_id', $roomIds)->select('id');
        $rounds = StopRound::withTrashed()->whereIn('game_id', $games)->select('id');

        StopAnswerReport::withTrashed()->whereIn('game_id', $games)->forceDelete();
        StopAnswer::withTrashed()->whereIn('round_id', $rounds)->forceDelete();
        StopRound::withTrashed()->whereIn('game_id', $games)->forceDelete();
        StopPlayer::withTrashed()->whereIn('game_id', $games)->forceDelete();
        StopGame::withTrashed()->whereIn('room_id', $roomIds)->forceDelete();

        return StopRoom::withTrashed()->whereIn('id', $roomIds)->forceDelete();
    }
}
