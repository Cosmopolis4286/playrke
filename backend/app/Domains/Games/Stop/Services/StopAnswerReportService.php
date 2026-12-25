<?php

declare(strict_types=1);

namespace App\Domains\Games\Stop\Services;

use App\Domains\Games\Stop\Enums\StopRoundStatus;
use App\Domains\Games\Stop\Exceptions\StopException;
use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopAnswerReport;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRound;
use Illuminate\Database\QueryException;

/**
 * Reportar la respuesta de otro jugador (ofensiva, spam u otra) durante la revisión de una ronda cerrada.
 * Solo reportan quienes juegan esa partida, una vez por respuesta y con un tope por partida; cuando suficientes
 * jugadores distintos la reportan como ofensiva o spam, deja de mostrarse a los demás (`•••`).
 */
final class StopAnswerReportService
{
    /** Motivos que cuentan para ocultar la respuesta (el resto solo queda registrado para la operación). */
    public const HIDING_REASONS = ['offensive', 'spam'];
    public const REASONS = ['offensive', 'spam', 'other'];

    /**
     * De estas respuestas, las reportadas como ofensivas o spam por al menos el umbral de jugadores distintos.
     *
     * @param list<string> $answerIds
     *
     * @return list<string>
     */
    public function hiddenAnswerIds(array $answerIds) : array
    {
        if ($answerIds === []) {
            return [];
        }

        return StopAnswerReport::query()->whereIn('answer_id', $answerIds)->whereIn('reason', self::HIDING_REASONS)
            ->groupBy('answer_id')->havingRaw('COUNT(*) >= ?', [max(1, (int) config('stop.reports.hide_threshold'))])
            ->pluck('answer_id')->map(fn ($id) => (string) $id)->all();
    }

    /** @return array{hidden: bool} */
    public function report(string $answerId, string $userId, string $reason) : array
    {
        $answer = StopAnswer::query()->findOrFail($answerId);
        $round = StopRound::query()->findOrFail($answer->round_id);

        if (! StopPlayer::query()->where(['game_id' => $round->game_id, 'user_id' => $userId])->exists()) {
            throw StopException::notInGame();
        }

        // Solo en la revisión (ronda cerrada) y nunca la propia: el reporte es para lo que ven los demás.
        if ($round->status !== StopRoundStatus::CLOSED->value || (string) $answer->user_id === $userId) {
            throw StopException::cannotReport();
        }

        $already = StopAnswerReport::query()->where(['answer_id' => $answer->id, 'reporter_id' => $userId])->exists();
        if (! $already) {
            $made = StopAnswerReport::query()->where(['game_id' => $round->game_id, 'reporter_id' => $userId])->count();
            if ($made >= (int) config('stop.reports.max_per_game')) {
                throw StopException::tooManyReports();
            }

            try {
                StopAnswerReport::create([
                    'answer_id' => $answer->id, 'round_id' => $round->id, 'game_id' => $round->game_id, 'reporter_id' => $userId, 'reason' => $reason,
                ]);
            } catch (QueryException) {
                // Dos envíos a la vez: el segundo choca con el índice único y cuenta como ya reportado.
            }
        }

        // El reporte puede ocultar la respuesta a los demás: la revisión en caché ya no vale.
        StopStatePresenter::forgetReveal($round);

        return ['hidden' => in_array($answer->id, $this->hiddenAnswerIds([(string) $answer->id]), true)];
    }
}
