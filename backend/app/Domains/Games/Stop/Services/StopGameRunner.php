<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Events\Games\Stop\StopGameEvent;
use App\Events\Games\Stop\StopGameFinished;
use App\Events\Games\Stop\StopRoundClosed;
use App\Events\Games\Stop\StopRoundStarted;
use App\Events\Games\Stop\StopStopPressed;
use App\Jobs\Games\Stop\AdvanceStopGame;
use App\Jobs\Games\Stop\CloseStopRound;
use App\Jobs\Games\Stop\PlayStopBot;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Orquesta una partida en vivo: ejecuta las reglas del dominio (StopGameService
 * / StopRoundService), avisa a los jugadores por tiempo real y programa los
 * jobs de cierre y avance. El dominio no sabe de websockets ni de colas.
 */
final class StopGameRunner
{
    public function __construct(
        private readonly StopGameService $games,
        private readonly StopRoundService $rounds,
        private readonly StopStatePresenter $presenter,
    ) {
    }

    /** Siguiente ronda o fin de la partida. Ignora despachos duplicados de una ronda ya superada. */
    public function advance(string $gameId, int $afterRound, ?CarbonInterface $now = null) : void
    {
        $game = StopGame::query()->findOrFail($gameId);
        if ($game->current_round !== $afterRound || $game->status !== 'playing') {
            return;
        }

        $next = $this->games->advance($game, $now);

        if ($next) {
            $this->announceRound($next);

            return;
        }

        // Aviso liviano: el ranking final lo pide cada cliente por HTTP (50 jugadores no caben en un mensaje de Reverb).
        $this->broadcast(new StopGameFinished($gameId, ['status' => (string) StopGame::query()->whereKey($gameId)->value('status')]));
    }

    /** Cierra la ronda y anuncia la revisión. No repite el aviso si ya estaba cerrada. */
    public function closeRound(string $roundId, ?CarbonInterface $now = null) : void
    {
        // Partida cancelada a mano (un admin cerró la sala): el cierre programado ya no puntúa ni anuncia nada.
        $gameId = StopRound::query()->whereKey($roundId)->value('game_id');
        if ($gameId && StopGame::query()->whereKey($gameId)->value('status') === 'cancelled') {
            return;
        }

        $summary = $this->rounds->closeRound($roundId, $now);
        if ($summary['already_closed']) {
            return;
        }

        $round = StopRound::query()->findOrFail($roundId);
        // Aviso liviano: la revisión con las respuestas de todos pesa decenas de KB en una sala llena y Reverb corta
        // a 10 KB; cada cliente la pide por HTTP (snapshot) con un pequeño desfase.
        $this->broadcast(new StopRoundClosed((string) $round->game_id, ['round_id' => (string) $round->id, 'number' => (int) $round->number]));
        AdvanceStopGame::dispatch((string) $round->game_id, $round->number)
            ->delay(now()->addSeconds(StopRevealTiming::seconds(StopPlayer::query()->where('game_id', $round->game_id)->count())));
    }

    public function pressStop(string $roundId, string $userId, ?CarbonInterface $now = null) : StopRound
    {
        $round = $this->rounds->pressStop($roundId, $userId, $now);

        $this->broadcast(new StopStopPressed((string) $round->game_id, [
            'round_id' => (string) $round->id,
            'stopped_by_user_id' => (string) $round->stopped_by_user_id,
            'grace_ends_at_ms' => (int) round($round->grace_ends_at->getPreciseTimestamp(3)),
        ]));
        CloseStopRound::dispatch((string) $round->id)->delay($round->grace_ends_at->copy()->addSecond());

        return $round;
    }

    public function start(StopGame $game, ?CarbonInterface $now = null) : StopRound
    {
        $round = $this->games->start($game, $now);
        $this->announceRound($round);

        return $round;
    }

    private function announceRound(StopRound $round) : void
    {
        $this->broadcast(new StopRoundStarted((string) $round->game_id, ['round' => $this->presenter->round($round)]));
        CloseStopRound::dispatch((string) $round->id)->delay($round->ends_at->copy()->addSecond());
        $this->dispatchBots($round);
    }

    /** Un fallo del tiempo real nunca debe romper el juego: los clientes se resincronizan por HTTP. */
    private function broadcast(StopGameEvent $event) : void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            Log::warning('[Stop] broadcast falló: ' . $e->getMessage(), ['event' => $event::name()]);
        }
    }

    /** Modo práctica: cada bot responde su ronda pasado un tiempo «de pensar» según el nivel. */
    private function dispatchBots(StopRound $round) : void
    {
        $room = StopRoom::query()->whereIn('id', StopGame::query()->where('id', $round->game_id)->select('room_id'))->first(['host_id', 'is_practice', 'bot_level', 'round_seconds']);
        if (! $room || ! $room->is_practice) {
            return;
        }

        $bots = app(StopBots::class);
        [$min, $max] = $bots->level($room->bot_level)['think'];
        $max = max($min, min($max, (int) floor($room->round_seconds * 0.8)));
        $botIds = StopPlayer::query()->where('game_id', $round->game_id)->where('user_id', '!=', (string) $room->host_id)->pluck('user_id');
        foreach ($botIds as $botId) {
            PlayStopBot::dispatch((string) $round->id, (string) $botId)->delay($round->started_at->copy()->addSeconds(random_int($min, $max)));
        }
    }
}
