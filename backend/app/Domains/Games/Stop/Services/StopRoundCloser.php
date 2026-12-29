<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopAnswerStatus;
use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\ValueObjects\StopScoringRules;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cierre de una ronda de Stop: valida las respuestas, aplica el consenso de palabras desconocidas, puntúa y guarda el
 * resultado. Todo ocurre con la fila de la ronda bloqueada (`lockForUpdate`), así que dos cierres a la vez no se pisan y es
 * idempotente. `StopRoundService::closeRound` delega aquí.
 */
final class StopRoundCloser
{
    public function __construct(
        private readonly StopAnswerValidator $validator,
        private readonly StopWordModerationService $moderation,
        private readonly StopRoundScorer $scorer,
    ) {
    }

    /**
     * Valida y puntúa la ronda una vez vencido su plazo (reloj o margen tras STOP). Idempotente: una segunda llamada
     * devuelve el mismo resumen.
     *
     * @return array{round_id: string, totals: array<string, int>, stopper_id: ?string, stop_adjustment: int, already_closed: bool}
     */
    public function close(string $roundId, CarbonInterface $now) : array
    {
        return DB::transaction(function() use ($roundId, $now) : array {
            $round = StopRound::query()->lockForUpdate()->findOrFail($roundId);

            if ($round->status === StopRoundStatus::CLOSED->value) {
                return $this->summary($round);
            }

            $deadline = $round->status === StopRoundStatus::STOPPED->value ? $round->grace_ends_at : $round->ends_at;
            if ($now->lt($deadline)) {
                throw StopException::notYetClosable();
            }

            $game = StopGame::query()->findOrFail($round->game_id);
            $room = StopRoom::query()->findOrFail($game->room_id);
            $playerIds = StopPlayer::query()->where('game_id', $game->id)->pluck('user_id')->map(fn ($id) => (string) $id)->all();

            $answers = StopAnswer::query()->where('round_id', $round->id)->get()->values();
            $checked = $this->applyUnknownConsensus($this->checkAnswers($round, $room, $answers));
            $this->registerUnknownWords($room, $checked);

            $stopper = $round->stopped_by_user_id ? (string) $round->stopped_by_user_id : null;
            $scored = $this->scorer->score(
                array_map(fn (array $c) => collect($c)->except('result')->all() + ['pending' => $c['result']['status'] === StopAnswerStatus::PENDING_REVIEW], $checked),
                array_map('strval', $round->category_ids),
                $playerIds,
                StopScoringRules::fromConfig($room->scoring),
                $stopper,
            );

            $this->saveResults($answers, $checked, $scored['answers']);
            $this->addScores((string) $game->id, $scored['totals']);

            $round->update([
                'status' => StopRoundStatus::CLOSED->value,
                'closed_at' => $now,
                'stop_adjustment' => $scored['stop_adjustment'],
            ]);

            return ['round_id' => (string) $round->id, 'totals' => $scored['totals'], 'stopper_id' => $stopper, 'stop_adjustment' => $scored['stop_adjustment'], 'already_closed' => false];
        });
    }

    /**
     * Suma los puntos de la ronda en un solo UPDATE (antes uno por jugador, con la fila de la ronda bloqueada). Los jugadores
     * que no suman nada no se tocan. Los ids y los puntos se castean a entero: no entra texto del usuario en el SQL.
     *
     * @param array<string, int> $totals puntos de la ronda por jugador
     */
    private function addScores(string $gameId, array $totals) : void
    {
        $deltas = array_filter($totals, fn ($points) => (int) $points !== 0);
        if ($deltas === []) {
            return;
        }

        $cases = '';
        foreach ($deltas as $userId => $points) {
            $cases .= ' WHEN ' . (int) $userId . ' THEN ' . (int) $points;
        }

        StopPlayer::query()->where('game_id', $gameId)->whereIn('user_id', array_map('strval', array_keys($deltas)))
            ->update(['total_score' => DB::raw('total_score + CASE user_id' . $cases . ' ELSE 0 END')]);
    }

    /**
     * Una palabra fuera del diccionario que escriben al menos `stop.unknown_word_consensus_min` jugadores distintos en la
     * misma categoría vale en esta ronda: el diccionario es corto y una palabra real no debe quedarse en 0 puntos para todos.
     * Debe tener forma de palabra (letras, hasta 3 palabras). Sigue en la cola de votación para aprenderla.
     *
     * @param array<int, array{user_id: string, category_id: string, normalized: string, valid: bool, result: array{status: StopAnswerStatus, reason: ?string}}> $checked
     *
     * @return array<int, array{user_id: string, category_id: string, normalized: string, valid: bool, result: array{status: StopAnswerStatus, reason: ?string}}>
     */
    private function applyUnknownConsensus(array $checked) : array
    {
        $min = (int) config('stop.unknown_word_consensus_min');
        if ($min < 2) {
            return $checked;
        }

        $writers = [];
        foreach ($checked as $c) {
            if ($c['result']['status'] === StopAnswerStatus::PENDING_REVIEW && $c['result']['reason'] === StopAnswerValidator::REASON_UNKNOWN_WORD
                && StopWordModerationService::looksLikeAWord($c['normalized'])) {
                $writers[$c['category_id'] . '|' . $c['normalized']][$c['user_id']] = true;
            }
        }

        foreach ($checked as $index => $c) {
            if (count($writers[$c['category_id'] . '|' . $c['normalized']] ?? []) >= $min && $c['result']['status'] === StopAnswerStatus::PENDING_REVIEW) {
                $checked[$index]['valid'] = true;
                $checked[$index]['result'] = ['status' => StopAnswerStatus::VALID, 'reason' => StopAnswerValidator::REASON_UNKNOWN_CONSENSUS];
            }
        }

        return $checked;
    }

    /**
     * Valida cada respuesta contra el diccionario.
     *
     * @param Collection<int, StopAnswer> $answers
     *
     * @return array<int, array{user_id: string, category_id: string, normalized: string, valid: bool, result: array{status: StopAnswerStatus, reason: ?string}}>
     */
    private function checkAnswers(StopRound $round, StopRoom $room, Collection $answers) : array
    {
        $results = $this->validator->validateMany(
            $round->letter,
            $answers->map(fn (StopAnswer $a) => ['category_id' => (string) $a->category_id, 'normalized' => $a->normalized])->all(),
            $room->locale,
        );

        $checked = [];
        foreach ($answers as $index => $answer) {
            $result = $results[$index];
            $checked[$index] = [
                'user_id' => (string) $answer->user_id,
                'category_id' => (string) $answer->category_id,
                // Un plural aprobado puntúa como su singular: «gato» y «gatos» son la misma palabra (compartida).
                'normalized' => $result['canonical'] ?? $answer->normalized,
                'valid' => $result['status'] === StopAnswerStatus::VALID,
                'result' => $result,
            ];
        }

        return $checked;
    }

    /**
     * Palabras fuera del diccionario (también las aceptadas por consenso): quedan pendientes para que los jugadores las voten.
     *
     * @param array<int, array{category_id: string, normalized: string, result: array{reason: ?string}}> $checked
     */
    private function registerUnknownWords(StopRoom $room, array $checked) : void
    {
        $this->moderation->registerUnknownBatch($room->locale, array_values(array_map(
            fn (array $c) => ['category_id' => $c['category_id'], 'normalized' => $c['normalized']],
            array_filter($checked, fn (array $c) => in_array($c['result']['reason'], [StopAnswerValidator::REASON_UNKNOWN_WORD, StopAnswerValidator::REASON_UNKNOWN_CONSENSUS], true)),
        )));
    }

    /**
     * Guarda estado, motivo y puntos de cada respuesta. Por lotes: una sala llena son cientos de respuestas, pero pocas
     * combinaciones distintas de estado, motivo y puntos. Un UPDATE por combinación en vez de uno por respuesta, con la fila
     * de la ronda bloqueada todo el rato.
     *
     * @param Collection<int, StopAnswer> $answers
     * @param array<int, int>             $points  puntos por respuesta (mismo índice)
     */
    private function saveResults(Collection $answers, array $checked, array $points) : void
    {
        $groups = [];
        foreach ($answers as $index => $answer) {
            $key = $checked[$index]['result']['status']->value . '|' . ($checked[$index]['result']['reason'] ?? '') . '|' . $points[$index];
            $groups[$key]['ids'][] = $answer->id;
            $groups[$key]['values'] = [
                'status' => $checked[$index]['result']['status']->value,
                'reason' => $checked[$index]['result']['reason'],
                'points' => $points[$index],
            ];
        }
        foreach ($groups as $group) {
            StopAnswer::query()->whereIn('id', $group['ids'])->update($group['values']);
        }
    }

    /** @return array{round_id: string, totals: array<string, int>, stopper_id: ?string, stop_adjustment: int, already_closed: bool} */
    private function summary(StopRound $round) : array
    {
        $totals = StopPlayer::query()->where('game_id', $round->game_id)->pluck('user_id')->mapWithKeys(fn ($id) => [(string) $id => 0])->all();
        foreach (StopAnswer::query()->where('round_id', $round->id)->get(['user_id', 'points']) as $answer) {
            $totals[(string) $answer->user_id] = ($totals[(string) $answer->user_id] ?? 0) + $answer->points;
        }

        $stopper = $round->stopped_by_user_id ? (string) $round->stopped_by_user_id : null;
        if ($stopper !== null) {
            $totals[$stopper] = ($totals[$stopper] ?? 0) + (int) $round->stop_adjustment;
        }

        return ['round_id' => (string) $round->id, 'totals' => $totals, 'stopper_id' => $stopper, 'stop_adjustment' => (int) $round->stop_adjustment, 'already_closed' => true];
    }
}
