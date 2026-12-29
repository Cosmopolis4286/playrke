<?php

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use Illuminate\Support\Facades\DB;

/**
 * Datos de la página de juego activo de Trivia: pregunta en curso (desde Redis), respuesta ya enviada, fase de
 * revelación, puntaje, power-ups y estado Battle del jugador. Extraído de TriviaGameController::play.
 */
final class TriviaPlayPagePresenter
{
    /**
     * @return array{redirect: string}|array{props: array<string, mixed>}
     */
    public function present(string $gameId, $user) : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        $game = $pgsql->table('trivia_games')
            ->where('id', $gameId)
            ->first();

        // Un jugador que recarga (o cuyo cliente se resincroniza tras perder el
        // evento de fin) después de terminada la partida va a los resultados
        // en vez de chocar con un 404.
        if ($game && $game->status === 'finished') {
            return ['redirect' => route('trivia.play.results', $gameId)];
        }

        if (! $game || ! in_array($game->status, ['playing', 'active', 'paused'], true)) {
            abort(404, 'Juego no encontrado');
        }

        // Solo los inscritos (y admin/anfitrión) ven la partida en curso: quien no pagó la entrada
        // no puede mirar la pregunta abierta para pasársela a quien sí juega.
        abort_unless(app(TriviaRoomAccess::class)->canAccessGame($user, $gameId), 404, 'Juego no encontrado');

        $room = $pgsql->table('trivia_rooms')
            ->where('id', $game->room_id)
            ->first();

        // ── Pote: prize_amount fijo o calculado desde entradas ────────────────
        $potAmount = $room->prize_amount > 0
            ? (float) $room->prize_amount
            : (float) (($room->entry_fee ?? 0) * ($game->player_count ?? 0));

        // ── Pregunta activa desde Redis ───────────────────────────────────────
        $stateRepo = app(GameStateRepositoryInterface::class);
        $questionData = $stateRepo->getCurrentQuestion($gameId);
        $gameState = $stateRepo->getState($gameId);

        $question = null;
        $myAnswer = null;
        $reveal = null;
        // Puntos de la pregunta en curso aún no revelada: se descuentan del
        // puntaje mostrado para que su salto no delate si se acertó.
        $pendingPoints = 0;
        if ($questionData) {
            $options = $questionData['options'] ?? [];
            if (is_string($options)) {
                $options = json_decode($options, true) ?? [];
            }
            $questionId = (string) ($questionData['question_id'] ?? $questionData['id'] ?? '');
            $timeLimit = (int) ($questionData['time_limit_seconds'] ?? $room->time_per_question ?? 20);
            $startedAtMs = isset($questionData['server_timestamp_ms']) ? (int) round((float) $questionData['server_timestamp_ms']) : null;
            $correctIndex = (int) ($questionData['correct_answer'] ?? $questionData['correct_option_index'] ?? 0);
            $explanation = filled($questionData['explanation'] ?? null) ? (string) $questionData['explanation'] : null;
            $closedAtMs = ! empty($questionData['closed_at_ms']) ? (int) round((float) $questionData['closed_at_ms']) : null;

            $question = [
                'id' => $questionId,
                'text' => $questionData['question_text'] ?? $questionData['text'] ?? '',
                'image' => $questionData['image_url'] ?? null,
                'options' => $options,
                'timeLimit' => $timeLimit,
                'category' => $questionData['category'] ?? null,
                'startedAtMs' => $startedAtMs,
                // Vencimiento personal: incluye el bonus de extra_time si este
                // jugador lo activó para la pregunta en curso.
                'deadlineMs' => $startedAtMs !== null
                    ? $startedAtMs + $timeLimit * 1000
                        + app(\App\Domains\Games\Trivia\Services\TriviaPowerUpService::class)
                            ->extraTimeBonusMs($gameId, (string) $user->id, $questionId)
                    : null,
            ];

            // Respuesta ya enviada a esta pregunta: tras recargar la página el
            // jugador ve su resultado en vez de una pregunta "nueva" que el
            // servidor le rechazaría con 409.
            $answer = $pgsql->table('trivia_answers')
                ->where('game_id', $gameId)
                ->where('player_id', (string) $user->id)
                ->where('question_id', $questionId)
                ->whereNull('deleted_at')
                ->first();

            if ($answer) {
                $myAnswer = [
                    'question_id' => $questionId,
                    'selected_option_index' => (int) $answer->selected_option_index,
                    'is_late' => (bool) ($answer->is_late ?? false),
                ];

                // El resultado solo se revela con la pregunta cerrada; antes
                // permitiría pasarle la respuesta a quien aún no responde.
                if ($closedAtMs !== null) {
                    $myAnswer += [
                        'is_correct' => (bool) $answer->is_correct,
                        'points_earned' => (int) $answer->points_earned,
                        'correct_option_index' => $correctIndex,
                    ];
                } else {
                    $pendingPoints = (int) $answer->points_earned;
                }
            }

            // Pregunta ya cerrada (fase de revelación) al cargar la página.
            if ($closedAtMs !== null) {
                $stats = \App\Domains\Games\Trivia\Services\TriviaQuestionStats::forQuestion($gameId, $questionId, count($options));
                $reveal = [
                    'question_id' => $questionId,
                    'correct_option_index' => $correctIndex,
                    'distribution' => $stats['distribution'],
                    'answered_count' => $stats['answered'],
                    'player_count' => count($gameState?->playerIds ?? []),
                    'next_question_at_ms' => $closedAtMs + \App\Domains\Games\Trivia\Services\GameEngineService::revealSecondsFor($explanation) * 1000,
                    'explanation' => $explanation,
                ];
            }
        }

        $currentQuestionIndex = $gameState?->currentQuestionIndex ?? ($game->current_question_index ?? 0);
        $totalQuestions = $gameState?->totalQuestions ?? ($room->question_count ?? 10);

        // ── Power-ups disponibles del jugador (null si la sala no los habilita) ──
        $participant = $pgsql->table('trivia_participants')
            ->where('room_id', $room->id)
            ->where('user_id', (string) $user->id)
            ->whereNull('deleted_at')
            ->first();

        $powerUps = null;
        if ($participant && $participant->power_ups) {
            $total = json_decode($participant->power_ups, true) ?? [];
            $used = json_decode($participant->power_ups_used ?? '[]', true) ?? [];
            $powerUps = collect($total)->mapWithKeys(fn ($count, $type) => [
                $type => max(0, (int) $count - (int) ($used[$type] ?? 0)),
            ])->all();
        }

        // ── Trivia Battle: estado propio (null en salas clásicas o con el modo apagado) ──
        $battleService = app(\App\Domains\Games\Trivia\Services\TriviaBattleService::class);
        $battle = $battleService->isBattleRoom((string) $room->id)
            ? $battleService->snapshotFor($gameId, (string) $room->id, (string) $user->id, $currentQuestionIndex, $questionData)
            : null;

        return ['props' => [
            'battle' => $battle,
            'room' => [
                'id' => (string) $room->id,
                'code' => $room->code,
                'title' => $room->title,
                'potAmount' => $potAmount,
                'currentPlayers' => $game->player_count ?? 0,
                'maxPlayers' => $room->max_players ?? 100,
            ],
            'game' => [
                'id' => $gameId,
                'currentQuestion' => $currentQuestionIndex,
                'totalQuestions' => $totalQuestions,
                'isPaused' => $game->status === 'paused',
            ],
            'question' => $question,
            'myAnswer' => $myAnswer,
            'reveal' => $reveal,
            'score' => (int) ($pgsql->table('trivia_scores')
                ->where('game_id', $gameId)
                ->where('player_id', (string) $user->id)
                ->value('final_score') ?? 0) - $pendingPoints,
            // Reloj del servidor al renderizar: el cliente estima su desfase
            // y cuenta hacia deadlineMs con la hora del servidor.
            'serverNowMs' => (int) round(microtime(true) * 1000),
            'player' => [
                'id' => (string) $user->id,
                'name' => TriviaPlayerName::forUser($user),
                'avatar' => $user->avatar ?? null,
            ],
            'powerUps' => $powerUps,
            // El host puede pausar/reanudar manualmente (TriviaRoomPolicy::start,
            // misma regla que iniciar la partida) — admins también cuentan aunque
            // no sean el host_id exacto. $room aquí es un stdClass (query builder
            // crudo), no el modelo Eloquent que la Policy espera, así que se
            // recarga como TriviaRoom en vez de forzar Gate sobre un stdClass.
            'isHost' => app(\App\Domains\Games\Trivia\Policies\TriviaRoomPolicy::class)
                ->start($user, \App\Domains\Games\Trivia\Models\TriviaRoom::findOrFail($room->id)),
        ]];
    }
}
