<?php

namespace App\Domains\Games\Bingo\Services\Game;

use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Services\Room\BingoRoomStatsAggregator;
use App\Models\GameParticipation;
use App\Models\Games\Common\Utils\GameStatus;
use App\Services\Games\GameCompletionService;
use App\Services\User\UserLevelService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cierre de ronda y de sala: marca estados, programa la ronda siguiente, agrega estadísticas, reporta partidas
 * jugadas (XP, logros) y alerta si una ronda termina sin ganador. Extraído de BingoDrawService.
 */
final class BingoRoundCloser
{
    public function __construct(
        private readonly BingoRoomStatsAggregator $statsAggregator,
        private readonly GameCompletionService $gameCompletionService,
        private readonly UserLevelService $userLevelService,
    ) {
    }

    /** Ver closeRoomIfFinalRound(): corre tras confirmar el cierre de la sala. */
    public function afterRoomFinished(BingoRoom $room) : void
    {
        // Pagar al creador su comisión (+ fondos del premio en Premio/Servicio
        // puras) de las ventas con billetera. Nunca lanza: un fallo queda como
        // alerta de conciliación. Idempotente si el cierre se reintenta.
        try {
            app(\App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomCreatorPayoutService::class)->payoutOnClose($room);
        } catch (Throwable $e) {
            Log::error('[BingoDrawService] Error al pagar al creador de la sala', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $room->refresh();
            $this->statsAggregator->aggregate($room);
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] Error al calcular estadísticas de sala', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->reportGamesPlayed($room);
    }

    /**
     * Ronda cerrada sin ganador (p. ej. ningún cartón elegible porque todos los
     * pagos seguían en revisión) con bote en dinero: queda como alerta de
     * conciliación para decidir su destino, en vez de quedar el bote olvidado.
     */
    public function alertRoundWithoutWinner(BingoRoom $room, BingoRound $round) : void
    {
        $pool = (float) ($room->fresh()?->prize_pool ?? 0);
        if ($pool <= 0) {
            return;
        }

        app(\App\Services\Platform\FinancialReconciliationService::class)->record(
            type: \App\Models\Platform\FinancialReconciliationItem::TYPE_BINGO_ROUND_NO_WINNER,
            message: "La ronda {$round->round} de la sala #{$room->uuid_code} terminó sin ganador con bote de {$pool} USD: decidir su destino.",
            amount: $pool,
            roomId: (string) $room->id,
            idempotencyKey: "bingo-round-no-winner-{$round->id}",
            details: ['round_id' => (string) $round->id, 'currency' => 'USD'],
        );
    }

    /**
     * Si la ronda que acaba de terminar es la última configurada para la sala,
     * cambia el status de la sala a FINISHED y registra finished_at.
     */
    public function closeRoomIfFinalRound(BingoRoom $room, BingoRound $round) : void
    {
        // Obtener número total de rondas desde la configuración de la sala
        $config = $room->relationLoaded('config') ? $room->config : $room->load('config')->config;
        $totalRounds = (int) ($config?->rounds ?? 1);

        // Contar cuántas rondas están ya FINISHED (incluyendo la que acaba de cerrarse)
        $finishedRounds = BingoRound::where('room_id', (string) $room->id)
            ->where('status', 'FINISHED')
            ->count();

        Log::info('[BingoDrawService] Evaluando cierre de sala', [
            'room_id' => $room->id,
            'round_finished' => $round->round,
            'total_rounds' => $totalRounds,
            'finished_count' => $finishedRounds,
        ]);

        if ($finishedRounds < $totalRounds) {
            // Quedan rondas pendientes — no cerrar la sala todavía.
            $this->scheduleNextRound($room);

            return;
        }

        // Es la ronda final: cambiar status de la sala a FINISHED
        $finishedId = GameStatus::codeToId('FINISHED');

        if (! $finishedId) {
            Log::warning('[BingoDrawService] No existe GameStatus con code=FINISHED — sala no cerrada automáticamente');

            return;
        }

        $room->update([
            'status_id' => $finishedId,
            'finished_at' => now(),
        ]);

        Log::info('[BingoDrawService] Sala cerrada (FINISHED)', [
            'room_id' => $room->id,
            'status_id' => $finishedId,
            'finished_at' => now()->toISOString(),
        ]);

        // Efectos externos al cierre (pago al creador, estadísticas, partidas
        // jugadas) DESPUÉS de confirmar la transacción de closeRoundAndRoom():
        // dentro de ella alargaban los locks de ronda/sala, y si la transacción
        // se revertía igual quedaban hechos.
        DB::afterCommit(fn () => $this->afterRoomFinished($room));
    }

    /**
     * Marca la ronda como FINISHED y registra la última ficha.
     */
    public function closeRound(BingoRound $round) : void
    {
        $round->update([
            'status' => 'FINISHED',
            // Filtrar también por round_id para no coger el último chip de otra ronda
            // en juegos multi-ronda con timestamps de segundo granularity.
            'last_chip' => BingoDraw::where('room_id', (string) $round->room_id)
                ->where('round_id', (string) $round->id)
                ->orderBy('created_at', 'desc')
                ->value('chip'),
        ]);

        BingoGameService::forgetRoundCache((string) $round->room_id);

        Log::info('[BingoDrawService] Ronda cerrada', [
            'round_id' => $round->id,
            'round' => $round->round,
        ]);
    }

    /**
     * Cierra la ronda y luego la sala (si es la ronda final) dentro de una
     * transacción para evitar el estado inconsistente "ronda FINISHED + sala IN_PROGRESS".
     * Si closeRoomIfFinalRound() falla, lanza excepción y la transacción revierte
     * el cierre de ronda también — el reintento del job lo reintenta completo.
     */
    public function closeRoundAndRoom(BingoRound $round, BingoRoom $room) : void
    {
        DB::transaction(function() use ($round, $room) {
            $this->closeRound($round);
            $this->closeRoomIfFinalRound($room, $round);
        });

        // Ya confirmado: que el resync (draw-state) vea la ronda nueva y no la que acaba de cerrar.
        BingoGameService::forgetRoundCache((string) $room->id);
    }

    /**
     * Registra "partida jugada" (XP/logros) para cada jugador de la sala que ya
     * cerró. Los ganadores ya recibieron su XP de victoria en claimCardWin(); aquí
     * solo se les evita duplicar la entrada de "partida jugada" via reportParticipation,
     * que ya la registra junto con el XP de victoria. Vendedores/administradores de
     * la sala (role SELLER/ADMIN) no cuentan como jugadores para este propósito.
     */
    public function reportGamesPlayed(BingoRoom $room) : void
    {
        try {
            $players = BingoRoomUser::where('room_id', (string) $room->id)->get()
                ->filter(fn (BingoRoomUser $ru) => $ru->isPlayer());

            $xpForPlaying = $this->userLevelService->calculateXpReward('game_played');

            foreach ($players as $roomUser) {
                if ($roomUser->winner === 'Y') {
                    // Ya se registró en claimCardWin() con won=true.
                    continue;
                }

                $user = $roomUser->user;
                if (! $user) {
                    continue;
                }

                $this->gameCompletionService->reportParticipation(
                    user: $user,
                    game: GameParticipation::GAME_BINGO,
                    won: false,
                    xp: $xpForPlaying,
                    roomId: (string) $room->id,
                );
            }
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] Error al registrar partidas jugadas de la sala', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Terminó una ronda y quedan más: la siguiente empieza tras la pausa de
     * la sala (bingo_rooms_config.round_pause_seconds) o, si no la tiene, la
     * global config('bingo.round_pause_seconds'). Se fija su start_time (runDraw no
     * la arranca antes), se despacha el sorteo para ese momento y se avisa a
     * los clientes para la cuenta regresiva. Antes la ronda siguiente empezaba
     * en el próximo minuto del cron, sin aviso ni pausa.
     */
    public function scheduleNextRound(BingoRoom $room) : void
    {
        $next = BingoRound::where('room_id', (string) $room->id)
            ->where('status', 'ACTIVE')
            ->orderBy('round')
            ->first();

        if (! $next) {
            return;
        }

        $pause = $room->config?->round_pause_seconds ?? config('bingo.round_pause_seconds', 30);
        $startsAt = now()->addSeconds(max(0, (int) $pause));
        $next->forceFill(['start_time' => $startsAt])->save();

        // El job corre recién al terminar la pausa (el cierre ya está
        // confirmado); si este cierre se revirtiera, la ronda seguiría ACTIVE y
        // runDraw la tomaría igual. El aviso a los clientes es informativo.
        \App\Domains\Games\Bingo\Jobs\StartBingoDrawJob::dispatch((string) $room->id)->delay($startsAt);

        try {
            broadcast(new \App\Domains\Games\Bingo\Events\BingoRoundStarting((int) $room->id, (int) $next->round, $startsAt->toIso8601String()));
        } catch (Throwable $e) {
            Log::warning('[BingoDrawService] No se pudo avisar el inicio de la próxima ronda', [
                'room_id' => $room->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
