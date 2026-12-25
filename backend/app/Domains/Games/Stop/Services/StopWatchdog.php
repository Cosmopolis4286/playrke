<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Red de seguridad de las partidas en vivo: si un job de cierre o de avance se perdió
 * (worker caído, despliegue, cola atrasada), retoma la partida por su cuenta. Cada paso
 * es idempotente, así que convive sin problema con los jobs normales.
 */
final class StopWatchdog
{
    /** Segundos de cortesía tras un vencimiento antes de intervenir (deja trabajar al job normal). */
    private const SLACK_SECONDS = 15;

    public function __construct(private readonly StopGameRunner $runner, private readonly StopLobbyBroadcaster $lobby)
    {
    }

    /** @return array{closed: int, advanced: int, cancelled: int, errors: int} */
    public function sweep(?CarbonInterface $now = null) : array
    {
        $now ??= now();
        $result = ['closed' => 0, 'advanced' => 0, 'cancelled' => 0, 'errors' => 0];

        $this->closeOverdueRounds($now, $result);
        $this->advanceStalledGames($now, $result);
        $this->cancelAbandonedRooms($now, $result);

        return $result;
    }

    /** @param array<string, int> $result */
    private function advanceStalledGames(CarbonInterface $now, array &$result) : void
    {
        $limit = $now->copy()->subSeconds((int) config('stop.reveal_seconds') + self::SLACK_SECONDS);

        // Una sola consulta: partidas en juego cuya ronda actual cerró hace más de la revisión + cortesía (antes, una por partida).
        $games = StopGame::query()->where('stop_games.status', StopGameStatus::PLAYING->value)
            ->join('stop_rounds', fn ($join) => $join->on('stop_rounds.game_id', '=', 'stop_games.id')->on('stop_rounds.number', '=', 'stop_games.current_round'))
            ->whereNull('stop_rounds.deleted_at')->where('stop_rounds.status', StopRoundStatus::CLOSED->value)->where('stop_rounds.closed_at', '<', $limit)
            ->get(['stop_games.id', 'stop_games.current_round']);
        foreach ($games as $game) {
            $this->attempt($result, 'advanced', fn () => $this->runner->advance((string) $game->id, (int) $game->current_round, $now));
        }
    }

    /** @param array<string, int> $result */
    private function attempt(array &$result, string $key, callable $action) : void
    {
        try {
            $action();
            $result[$key]++;
        } catch (StopException $e) {
            // Otro camino ya la resolvió (job normal u otro barrido): no cuenta como error. Cualquier otro error de
            // reglas sí: antes se tragaba y la partida quedaba atascada en silencio.
            if (! in_array($e->errorCode(), ['STOP_GAME_NOT_PLAYING', 'STOP_NOT_YET_CLOSABLE'], true)) {
                $result['errors']++;
                Log::error('[Stop] watchdog: ' . $e->errorCode());
            }
        } catch (Throwable $e) {
            $result['errors']++;
            Log::error('[Stop] watchdog: ' . $e->getMessage());
        }
    }

    /** @param array<string, int> $result */
    private function cancelAbandonedRooms(CarbonInterface $now, array &$result) : void
    {
        $limit = $now->copy()->subMinutes((int) config('stop.waiting_ttl_minutes'));

        $games = StopGame::query()->where('status', StopGameStatus::WAITING->value)->where('created_at', '<', $limit)->get(['id', 'room_id']);
        foreach ($games as $game) {
            $this->attempt($result, 'cancelled', function() use ($game) : void {
                // Condicional: si el anfitrión empezó entre la lectura y este punto, no se toca la partida en juego.
                $cancelled = StopGame::query()->whereKey($game->id)->where('status', StopGameStatus::WAITING->value)
                    ->update(['status' => StopGameStatus::CANCELLED->value]);
                if ($cancelled > 0) {
                    StopRoom::query()->whereKey($game->room_id)->update(['status' => StopGameStatus::CANCELLED->value]);
                    $this->lobby->roomClosed($game);
                }
            });
        }
    }

    /** @param array<string, int> $result */
    private function closeOverdueRounds(CarbonInterface $now, array &$result) : void
    {
        $limit = $now->copy()->subSeconds(self::SLACK_SECONDS);

        $rounds = StopRound::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', StopRoundStatus::OPEN->value)->where('ends_at', '<', $limit))
                ->orWhere(fn ($q) => $q->where('status', StopRoundStatus::STOPPED->value)->where('grace_ends_at', '<', $limit)))
            ->pluck('id');

        foreach ($rounds as $roundId) {
            $this->attempt($result, 'closed', fn () => $this->runner->closeRound((string) $roundId, $now));
        }
    }
}
