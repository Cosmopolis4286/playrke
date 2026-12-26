<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Models\TriviaGame;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Models\TriviaScore;
use App\Domains\Games\Trivia\Services\PrizeDistributionService;
use App\Models\Games\Trivia\TriviaParticipant;
use App\Services\Commands\CommandService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reintenta acreditar premios de trivia que quedaron sin pagar tras un fallo
 * de PrizeDistributionService::distribute() (wallet inactiva, error
 * transitorio, o la distribución completa falló y GameEngineService::finishGame()
 * solo lo registró en log — ver el catch alrededor de "Distribuir premios").
 *
 * Se apoya en trivia_scores (ranking final, siempre persistido antes de
 * distribuir premios) en vez de trivia_participants.final_rank, porque este
 * último solo se llena si el pago llegó a intentarse — si distribute() falló
 * por completo, ningún participante tendría final_rank aunque sí ganó.
 *
 * El backoff/reintento en sí lo maneja GamePrizeService::payout() (FSM
 * waiting→processing→claimed) — este comando solo decide QUÉ ganadores
 * necesitan que se llame payoutOne(), no CUÁNDO reintentar cada uno.
 */
class RetryFailedTriviaPrizePayoutsCommand extends Command
{
    protected $description = 'Reintenta acreditar a la wallet los premios de trivia cuyo pago automático falló';
    protected $signature = 'trivia:retry-failed-prize-payouts';

    public function handle(PrizeDistributionService $prizeService) : void
    {
        $status = 'SUCCESS';
        $retried = 0;
        $skipped = 0;

        try {
            // Solo la ventana reciente: revisar toda la historia cada 5 minutos (con varias consultas por partida) crece sin límite.
            $window = max(1, (int) config('trivia.prizes.retry_window_days', 14));
            $gameIds = TriviaGame::where('status', 'finished')
                ->where(fn ($q) => $q->where('ended_at', '>=', now()->subDays($window))->orWhereNull('ended_at'))
                ->pluck('room_id', 'id');
            $rooms = TriviaRoom::whereIn('id', $gameIds->values()->unique()->all())->get()->keyBy(fn (TriviaRoom $r) => (string) $r->id);

            foreach ($gameIds as $gameId => $roomId) {
                $room = $rooms[(string) $roomId] ?? null;

                if (! $room || (float) $room->prize_amount <= 0 && (float) $room->sponsor_prize <= 0 && $room->prize_model !== 'pool') {
                    continue;
                }

                $winnerScores = TriviaScore::where('game_id', (string) $gameId)
                    ->whereNotNull('position')
                    ->orderBy('position')
                    ->get(['player_id', 'position', 'correct_answers', 'average_response_time_ms']);

                if ($winnerScores->isEmpty()) {
                    continue;
                }

                // Mismo plan que usó el cierre de la partida (puestos sin dueño y empates incluidos).
                $plan = $prizeService->planPayouts($room, $winnerScores->map(fn ($score) => [
                    'playerId' => (string) $score->player_id,
                    'position' => (int) $score->position,
                    'correctAnswers' => (int) $score->correct_answers,
                    'avgTimeMs' => (float) $score->average_response_time_ms,
                ])->all());
                $currencyId = (string) $room->prize_currency_id;

                foreach ($plan as $item) {
                    $score = $winnerScores->firstWhere('player_id', $item['playerId']);
                    $amount = $item['amount'];

                    if (! $score) {
                        continue;
                    }

                    $participant = TriviaParticipant::where('room_id', $roomId)
                        ->where('user_id', $score->player_id)
                        ->first();

                    // isDisputed() excluido a propósito: un premio revertido por
                    // disputa (ver GamePrizeService::disputeAndReverse()) NUNCA
                    // debe volver a pagarse automáticamente — sin este chequeo,
                    // este comando (cron cada 5 min) re-acreditaría un premio que
                    // un admin acaba de revertir manualmente por fraude detectado.
                    if (! $participant || $participant->isClaimed() || $participant->isCancelled() || $participant->isDisputed()) {
                        continue;
                    }

                    try {
                        $result = $prizeService->payoutOne($room, (string) $score->player_id, $item['position'], $amount, $currencyId);

                        if ($result) {
                            $retried++;
                            $this->info("Premio de trivia acreditado: sala {$room->code}, jugador {$score->player_id}.");
                        } else {
                            $skipped++;
                        }
                    } catch (Throwable $e) {
                        $skipped++;
                        Log::error('[Trivia:RetryPrizePayouts] Error al reintentar pago', [
                            'room_id' => (string) $roomId,
                            'player_id' => (string) $score->player_id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            $output = "Revisión completada. Premios acreditados: {$retried}. Aún pendientes: {$skipped}.";
        } catch (Throwable $e) {
            $status = 'ERROR';
            $output = sprintf(
                'Error al ejecutar la tarea: %s en archivo %s línea %d',
                $e->getMessage(),
                $e->getFile(),
                $e->getLine(),
            );
            $this->error($output);
        }

        // Envuelto en try/catch: si logCommandExecution() fallara por
        // cualquier motivo, el error visible al operador debe ser el
        // original de la tarea, no uno de logging que lo enmascare.
        try {
            app(CommandService::class)->logCommandExecution($this->signature, $output, $status);
        } catch (Throwable $logEx) {
            $this->error('No se pudo registrar la ejecución del comando: ' . $logEx->getMessage());
        }

        if ($status === 'SUCCESS') {
            $this->info($output);
        }
    }
}
