<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use Illuminate\Support\Facades\DB;

/**
 * Guarda el resultado final de una partida (puntajes y participantes) en pocas consultas.
 *
 * Antes eran 3 consultas por jugador (updateOrCreate + UPDATE del participante) dentro del job de avance: con
 * cientos de jugadores superaba el tiempo del job y la partida quedaba cerrada a medias. Aquí cada tramo de
 * jugadores es un solo UPDATE ... FROM (VALUES ...) por tabla.
 */
final class TriviaFinalResultsWriter
{
    private const CHUNK = 250;

    /** @param list<array<string, mixed>> $finalRanks filas de GameEngineService::buildFinalLeaderboard */
    public function write(string $gameId, string $roomId, array $finalRanks) : void
    {
        $db = DB::connection('pgsql_trivia');
        $now = now()->toDateTimeString();

        foreach (array_chunk($finalRanks, self::CHUNK) as $chunk) {
            $this->scores($db, $gameId, $chunk, $now);
            $this->participants($db, $roomId, $chunk, $now);
        }
    }

    /** @param list<array<string, mixed>> $chunk */
    private function participants(\Illuminate\Database\Connection $db, string $roomId, array $chunk, string $now) : void
    {
        $rows = [];
        $bindings = [];
        foreach ($chunk as $rank) {
            $rows[] = '(?::text, ?::int, ?::int, ?::int, ?::int, ?::numeric)';
            array_push(
                $bindings,
                (string) $rank['playerId'],
                (int) $rank['position'],
                (int) $rank['totalScore'],
                (int) $rank['correctAnswers'],
                (int) $rank['wrongAnswers'],
                round($rank['totalResponseTimeMs'] / 1000, 3),
            );
        }

        // 'playing' se conserva tal cual: el reparto de premios lo pasa después a 'winner' (ver PrizeDistributionService).
        $db->update(
            'UPDATE trivia_participants AS p SET final_rank = v.final_rank, total_score = v.total_score, correct_answers = v.correct_answers, '
            . "wrong_answers = v.wrong_answers, total_time = v.total_time, status = 'playing', updated_at = ? "
            . 'FROM (VALUES ' . implode(', ', $rows) . ') AS v(player_id, final_rank, total_score, correct_answers, wrong_answers, total_time) '
            . 'WHERE p.room_id = ? AND p.user_id::text = v.player_id',
            [$now, ...$bindings, $roomId],
        );
    }

    /** @param list<array<string, mixed>> $chunk */
    private function scores(\Illuminate\Database\Connection $db, string $gameId, array $chunk, string $now) : void
    {
        $rows = [];
        $bindings = [];
        foreach ($chunk as $rank) {
            $rows[] = '(?::text, ?::int, ?::int, ?::int, ?::int, ?::int, ?::int, ?::int, ?::int, ?::int)';
            array_push(
                $bindings,
                (string) $rank['playerId'],
                (int) $rank['totalScore'],
                (int) $rank['correctAnswers'],
                (int) $rank['wrongAnswers'],
                (int) round($rank['avgTimeMs']),
                (int) $rank['position'],
                (int) $rank['maxStreak'],
                (int) $rank['totalQuestions'],
                (int) $rank['totalResponseTimeMs'],
                $rank['position'] === 1 ? 1 : 0,
            );
        }

        $db->update(
            'UPDATE trivia_scores AS s SET final_score = v.final_score, correct_answers = v.correct_answers, wrong_answers = v.wrong_answers, '
            . 'average_response_time_ms = v.avg_ms, position = v.position, max_streak = v.max_streak, total_questions = v.total_questions, '
            . 'total_response_time_ms = v.total_ms, is_winner = (v.is_winner = 1), updated_at = ? '
            . 'FROM (VALUES ' . implode(', ', $rows) . ') AS v(player_id, final_score, correct_answers, wrong_answers, avg_ms, position, max_streak, total_questions, total_ms, is_winner) '
            . 'WHERE s.game_id = ? AND s.player_id = v.player_id AND s.deleted_at IS NULL',
            [$now, ...$bindings, $gameId],
        );
    }
}
