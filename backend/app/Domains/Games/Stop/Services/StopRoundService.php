<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Enums\StopGameStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Motor de una ronda de Stop, con el servidor como única autoridad del tiempo y
 * del orden. Toda mutación de la ronda toma el bloqueo de su fila
 * (`lockForUpdate`), así que dos ¡STOP! casi simultáneos tienen un único ganador
 * y una respuesta tardía no se cuela durante el cierre. `$now` se inyecta para
 * poder probar el reloj.
 */
final class StopRoundService
{
    public function __construct(
        private readonly StopAnswerValidator $validator,
        private readonly StopRoundSelector $selector,
        private readonly StopRoundCloser $closer,
    ) {
    }

    /**
     * Valida y puntúa la ronda una vez vencido su plazo (reloj o margen tras STOP). Idempotente: una segunda llamada
     * devuelve el mismo resumen.
     *
     * @return array{round_id: string, totals: array<string, int>, stopper_id: ?string, stop_adjustment: int, already_closed: bool}
     */
    public function closeRound(string $roundId, ?CarbonInterface $now = null) : array
    {
        return $this->closer->close($roundId, $now ?? now());
    }

    /** ¡STOP!: solo con todas las categorías llenas y solo el primero (orden estricto por bloqueo). */
    public function pressStop(string $roundId, string $userId, ?CarbonInterface $now = null) : StopRound
    {
        $now ??= now();

        return DB::transaction(function() use ($roundId, $userId, $now) : StopRound {
            $round = StopRound::query()->lockForUpdate()->findOrFail($roundId);
            $this->assertPlayer($round, $userId);

            if ($round->status === StopRoundStatus::STOPPED->value) {
                throw StopException::alreadyStopped();
            }
            if ($round->status !== StopRoundStatus::OPEN->value || ! $this->isAccepting($round, $now)) {
                throw StopException::roundNotAccepting();
            }

            $min = (int) config('stop.min_seconds_before_stop');
            if ($now->lt($round->started_at->copy()->addSeconds($min))) {
                throw StopException::stopTooEarly($min);
            }

            $mine = StopAnswer::query()->where('round_id', $round->id)->where('user_id', $userId)->get(['category_id', 'normalized']);
            if ($mine->count() < count($round->category_ids)) {
                throw StopException::incompleteAnswers();
            }

            $room = StopRoom::query()->whereKey(StopGame::query()->whereKey($round->game_id)->value('room_id'))->first(['locale', 'grace_seconds']);
            $grace = (int) ($room?->grace_seconds ?? 0);

            // Contra quien rellena basura para cortar la ronda a los demás: ninguna respuesta puede ser ya inválida de
            // forma segura (otra letra, o palabra rechazada por el diccionario). Las desconocidas sí valen: el diccionario es corto.
            $checks = $this->validator->validateMany(
                $round->letter,
                $mine->map(fn (StopAnswer $a) => ['category_id' => (string) $a->category_id, 'normalized' => $a->normalized])->all(),
                $room?->locale,
            );
            foreach ($checks as $check) {
                if ($check['status'] === StopAnswerStatus::INVALID) {
                    throw StopException::invalidAnswers();
                }
            }

            $round->update([
                'status' => StopRoundStatus::STOPPED->value,
                'stopped_by_user_id' => $userId,
                'stopped_at' => $now,
                'grace_ends_at' => $now->copy()->addSeconds($grace),
            ]);

            return $round->refresh();
        });
    }

    /**
     * Guarda (o corrige) la respuesta de un jugador. Un texto vacío borra la
     * respuesta. Idempotente: repetir el mismo texto no cambia nada.
     */
    public function saveAnswer(string $roundId, string $userId, string $categoryId, string $raw, ?CarbonInterface $now = null) : void
    {
        $now ??= now();

        DB::transaction(function() use ($roundId, $userId, $categoryId, $raw, $now) : void {
            // Bloqueo compartido: los jugadores que escriben a la vez no se serializan entre sí, pero siguen esperando a
            // ¡STOP! y al cierre (que toman el bloqueo exclusivo), así que una respuesta tardía no se cuela.
            $round = StopRound::query()->sharedLock()->findOrFail($roundId);
            $this->assertPlayer($round, $userId);

            if (! in_array($categoryId, array_map('strval', $round->category_ids), true)) {
                throw StopException::categoryNotInRound();
            }
            if (! $this->isAccepting($round, $now, $this->latencyGrace())) {
                throw StopException::roundNotAccepting();
            }

            $raw = mb_substr(trim($raw), 0, 80, 'UTF-8');
            $normalized = StopWordNormalizer::normalize($raw);
            if ($normalized === '') {
                // forceDelete: el índice único (ronda, jugador, categoría) no admite borrado lógico
                StopAnswer::withTrashed()->where(['round_id' => $round->id, 'user_id' => $userId, 'category_id' => $categoryId])->forceDelete();

                return;
            }

            StopAnswer::query()->updateOrCreate(
                ['round_id' => $round->id, 'user_id' => $userId, 'category_id' => $categoryId],
                ['raw' => $raw, 'normalized' => $normalized, 'status' => StopAnswerStatus::PENDING->value, 'reason' => null, 'points' => 0],
            );
        });
    }

    public function startRound(StopGame $game, ?CarbonInterface $now = null) : StopRound
    {
        $now ??= now();

        return DB::transaction(function() use ($game, $now) : StopRound {
            $game = StopGame::query()->lockForUpdate()->findOrFail($game->id);
            if ($game->status !== StopGameStatus::PLAYING->value) {
                throw StopException::gameNotPlaying();
            }

            $room = StopRoom::query()->findOrFail($game->room_id);
            [$letter, $categories] = $this->selector->select($game, $room);
            $startedAt = $now->copy()->addSeconds((int) config('stop.countdown_seconds'));

            $round = StopRound::create([
                'game_id' => $game->id,
                'number' => $game->current_round + 1,
                'letter' => $letter,
                'category_ids' => $categories,
                'status' => StopRoundStatus::OPEN->value,
                'started_at' => $startedAt,
                'ends_at' => $startedAt->copy()->addSeconds($room->round_seconds),
            ]);

            $game->update(['current_round' => $round->number]);

            return $round;
        });
    }

    private function assertPlayer(StopRound $round, string $userId) : void
    {
        $player = StopPlayer::query()->where(['game_id' => $round->game_id, 'user_id' => $userId])->first(['id', 'left_at']);
        if (! $player) {
            throw StopException::notInGame();
        }

        if ($player->left_at !== null) {
            throw StopException::playerLeft();
        }
    }

    /** Las respuestas se aceptan entre el fin de la cuenta regresiva y el vencimiento (o el margen tras STOP). */
    private function isAccepting(StopRound $round, CarbonInterface $now, int $graceMs = 0) : bool
    {
        if ($now->lt($round->started_at)) {
            return false;
        }

        return match ($round->status) {
            StopRoundStatus::OPEN->value => $now->lte($round->ends_at->copy()->addMilliseconds($graceMs)),
            StopRoundStatus::STOPPED->value => $now->lte($round->grace_ends_at->copy()->addMilliseconds($graceMs)),
            default => false,
        };
    }

    /**
     * Tolerancia (ms) para que llegue la última palabra escrita justo al vencer el reloj: la petición sale del móvil antes
     * del plazo pero llega después. Debe quedar por debajo del retraso con el que se programa el cierre (1 s).
     */
    private function latencyGrace() : int
    {
        return max(0, min(900, (int) config('stop.answer_latency_grace_ms')));
    }
}
