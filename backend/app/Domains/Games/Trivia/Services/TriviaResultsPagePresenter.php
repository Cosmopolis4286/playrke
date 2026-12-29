<?php

namespace App\Domains\Games\Trivia\Services;

use Illuminate\Support\Facades\DB;

/**
 * Datos de la página de resultados de una partida de Trivia: puntaje y posición del jugador, top 10, premio ganado y
 * resumen Battle. Extraído de TriviaGameController::playResults.
 */
final class TriviaResultsPagePresenter
{
    /** @return array<string, mixed> props de la página Games/Trivia/PlayResults */
    public function present(string $gameId, $user) : array
    {
        $pgsql = DB::connection('pgsql_trivia');

        // Obtener información del juego
        $game = $pgsql->table('trivia_games')
            ->where('id', $gameId)
            ->first();

        if (! $game) {
            abort(404, 'Juego no encontrado');
        }

        abort_unless(app(TriviaRoomAccess::class)->canViewResults($user, $gameId), 404, 'No participaste en esta partida.');

        // Obtener información de la sala
        $room = $pgsql->table('trivia_rooms')
            ->where('id', $game->room_id)
            ->first();

        // Obtener score del jugador actual
        $playerScore = $pgsql->table('trivia_scores')
            ->where('game_id', $gameId)
            ->where('player_id', (string) $user->id)
            ->first();

        // Obtener todos los scores para el ranking. El orden es la `position`
        // que GameEngineService::finishGame() calculó y con la que se pagaron
        // los premios (aciertos, tiempo, racha, inscripción); antes se ordenaba
        // por puntaje y el jugador podía verse 1º sin haber ganado el premio.
        $allScores = $pgsql->table('trivia_scores')
            ->where('game_id', $gameId)
            ->orderByRaw('position IS NULL')
            ->orderBy('position')
            ->orderBy('final_score', 'desc')
            ->orderBy('correct_answers', 'desc')
            ->get();

        // Calcular ranking del jugador
        $playerRank = 0;
        $totalPlayers = $allScores->count();

        foreach ($allScores as $index => $score) {
            if ($score->player_id === (string) $user->id) {
                $playerRank = $index + 1;

                break;
            }
        }

        // Obtener nombres de jugadores
        $playerIds = $allScores->pluck('player_id')->unique()->all();
        $playerNames = [];
        if (! empty($playerIds)) {
            $playerNames = DB::table('users')
                ->whereIn('id', $playerIds)
                ->select('id', DB::raw(TriviaPlayerName::sql() . ' as display_name'))
                ->get()
                ->pluck('display_name', 'id')
                ->all();
        }

        // Construir top players (top 10)
        $topPlayers = $allScores->take(10)->map(function($score, $index) use ($playerNames, $user) {
            return [
                'position' => $index + 1,
                'name' => $playerNames[$score->player_id] ?? 'Jugador',
                'score' => $score->final_score ?? 0,
                'correctAnswers' => $score->correct_answers ?? 0,
                'isCurrentPlayer' => $score->player_id === (string) $user->id,
            ];
        })->all();

        // Leer premio ganado desde trivia_participants (actualizado por PrizeDistributionService)
        $participantData = $pgsql->table('trivia_participants')
            ->where('room_id', $game->room_id)
            ->where('user_id', (string) $user->id)
            ->first();

        $wonPrize = $participantData && $participantData->prize_won > 0
            ? (float) $participantData->prize_won
            : null;

        $battleService = app(\App\Domains\Games\Trivia\Services\TriviaBattleService::class);

        return [
            'battle' => $battleService->isBattleRoom((string) $game->room_id)
                ? $battleService->summaryFor($gameId, (string) $user->id)
                : null,
            'game' => [
                'id' => $gameId,
                'roomTitle' => $room->title,
                'totalQuestions' => $room->question_count ?? 10,
                'correctAnswers' => $playerScore->correct_answers ?? 0,
                'finalScore' => $playerScore->final_score ?? 0,
                'rank' => $playerRank,
                'totalPlayers' => $totalPlayers,
                'wonPrize' => $wonPrize,
                // Distingue "no ganaste" de "esta sala no tenía premio": en una
                // sala gratuita el mensaje de "sin premio" no aplica.
                'hasPrize' => (float) ($room->prize_amount ?? 0) > 0 || (float) ($room->entry_fee ?? 0) > 0,
            ],
            'player' => [
                'id' => (string) $user->id,
                'name' => TriviaPlayerName::forUser($user),
                'avatar' => $user->avatar ?? null,
            ],
            'topPlayers' => $topPlayers,
        ];
    }
}
