<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Models\BaseModel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Reto diario de Trivia: las mismas preguntas para todos ese día, en solitario y sin dinero. El servidor reparte las
 * preguntas de una en una y mide el tiempo de cada una; el cliente nunca recibe la respuesta correcta antes de responder.
 *
 * Ciclo del intento: start/next (llega la pregunta, corre el tiempo) → answer (resultado y explicación) → next … → fin.
 * Entre una respuesta y la siguiente pregunta no corre tiempo: el jugador lee la explicación a su ritmo.
 */
final class TriviaDailyChallengeService
{
    private const DIFFICULTY_MIX = ['easy' => 2, 'medium' => 2, 'hard' => 1];

    public static function enabled() : bool
    {
        return (bool) config('trivia.daily.enabled');
    }

    /**
     * Registra la respuesta a la pregunta en curso y devuelve su resultado (con la respuesta correcta y la explicación).
     *
     * @return array<string, mixed>|null null si no hay pregunta en curso o no es esa pregunta
     */
    public function answer(string $userId, string $questionId, int $option) : ?array
    {
        $challenge = $this->challengeFor($this->today());
        $attempt = $challenge ? $this->attemptOf($challenge->id, $userId) : null;
        if (! $challenge || ! $attempt) {
            return null;
        }

        return $this->db()->transaction(function() use ($challenge, $attempt, $questionId, $option) {
            $locked = $this->db()->table('trivia_daily_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
            $ids = json_decode($challenge->question_ids, true);
            if ($locked->finished_at || ! $locked->question_sent_ms || ($ids[$locked->current_index] ?? null) !== $questionId) {
                return null;
            }

            return $this->record($challenge, $locked, $option);
        });
    }

    /**
     * Empieza el intento del día (si no existe) y entrega la pregunta que toca. Idempotente: pedirla de nuevo con la
     * pregunta ya en curso devuelve la misma con el tiempo que le queda.
     *
     * @return array<string, mixed>|null null si no hay reto, o si el intento ya terminó
     */
    public function begin(string $userId) : ?array
    {
        $challenge = self::enabled() ? $this->challengeFor($this->today()) : null;
        if (! $challenge) {
            return null;
        }

        $db = $this->db();
        $attempt = $this->attemptOf($challenge->id, $userId) ?? $this->createAttempt($challenge->id, $userId);

        return $db->transaction(function() use ($db, $challenge, $attempt) {
            $locked = $db->table('trivia_daily_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
            if ($locked->finished_at) {
                return null;
            }
            if (! $locked->question_sent_ms) {
                $db->table('trivia_daily_attempts')->where('id', $locked->id)->update(['question_sent_ms' => $this->now()]);
                $locked->question_sent_ms = $this->now();
            }

            return $this->questionPayload($challenge, $locked);
        });
    }

    /** @return list<array{rank: int, user_id: string, name: string, score: int, correct: int, time_ms: int}> */
    public function ranking(string $challengeId) : array
    {
        $rows = $this->db()->table('trivia_daily_attempts')
            ->where('challenge_id', $challengeId)->whereNotNull('finished_at')
            ->orderByDesc('score')->orderByDesc('correct_count')->orderBy('total_time_ms')
            ->limit((int) config('trivia.daily.ranking_size'))
            ->get(['user_id', 'score', 'correct_count', 'total_time_ms']);

        $names = User::query()->whereIn('id', $rows->pluck('user_id'))->pluck('username', 'id');

        return $rows->values()->map(fn ($r, $i) => [
            'rank' => $i + 1,
            'user_id' => (string) $r->user_id,
            'name' => (string) ($names[$r->user_id] ?? 'Jugador'),
            'score' => (int) $r->score,
            'correct' => (int) $r->correct_count,
            'time_ms' => (int) $r->total_time_ms,
        ])->all();
    }

    /**
     * Estado completo para la pantalla: reto del día, estado del jugador, pregunta en curso, ranking y racha.
     *
     * @return array<string, mixed>
     */
    public function state(string $userId) : array
    {
        if (! self::enabled()) {
            return ['available' => false, 'reason' => 'disabled'];
        }

        $challenge = $this->challengeFor($this->today());
        if (! $challenge) {
            return ['available' => false, 'reason' => 'no_questions'];
        }

        $attempt = $this->attemptOf($challenge->id, $userId);
        if ($attempt) {
            $attempt = $this->expireIfOverdue($challenge, $attempt);
        }

        $total = count(json_decode($challenge->question_ids, true));

        return [
            'available' => true,
            'date' => $challenge->challenge_date,
            'total' => $total,
            'seconds' => (int) config('trivia.daily.seconds_per_question'),
            'status' => ! $attempt ? 'new' : ($attempt->finished_at ? 'finished' : ($attempt->question_sent_ms ? 'playing' : 'between')),
            'answered' => $attempt ? (int) $attempt->current_index : 0,
            'question' => $attempt && ! $attempt->finished_at && $attempt->question_sent_ms ? $this->questionPayload($challenge, $attempt) : null,
            'summary' => $attempt?->finished_at ? $this->summary($attempt) : null,
            'streak' => $this->streak($userId),
            'ranking' => $this->ranking($challenge->id),
            'my_rank' => $attempt?->finished_at ? $this->rankOf($challenge->id, $attempt) : null,
        ];
    }

    /** Días seguidos con el reto terminado, contando hasta hoy (o hasta ayer si hoy aún no se juega). */
    public function streak(string $userId) : int
    {
        $dates = $this->db()->table('trivia_daily_attempts as a')
            ->join('trivia_daily_challenges as c', 'c.id', '=', 'a.challenge_id')
            ->where('a.user_id', $userId)->whereNotNull('a.finished_at')
            ->orderByDesc('c.challenge_date')->limit(400)->pluck('c.challenge_date')
            ->map(fn ($d) => CarbonImmutable::parse((string) $d)->toDateString())->all();

        $day = CarbonImmutable::parse($this->today());
        if (($dates[0] ?? null) !== $day->toDateString()) {
            $day = $day->subDay(); // hoy aún no jugado: la racha sigue viva hasta que acabe el día
        }

        $streak = 0;
        foreach ($dates as $date) {
            if ($date !== $day->toDateString()) {
                break;
            }
            $streak++;
            $day = $day->subDay();
        }

        return $streak;
    }

    public function today() : string
    {
        return CarbonImmutable::now()->toDateString();
    }

    private function attemptOf(string $challengeId, string $userId) : ?object
    {
        return $this->db()->table('trivia_daily_attempts')->where('challenge_id', $challengeId)->where('user_id', $userId)->first();
    }

    /** El reto de la fecha; si aún no existe lo arma (una sola vez: la fecha es única). Null si el banco no alcanza. */
    private function challengeFor(string $date) : ?object
    {
        $existing = $this->db()->table('trivia_daily_challenges')->where('challenge_date', $date)->first();
        if ($existing) {
            return $existing;
        }

        $ids = $this->pickQuestions($date);
        if (count($ids) < max(1, (int) config('trivia.daily.questions'))) {
            return null;
        }

        try {
            $this->db()->table('trivia_daily_challenges')->insert(['id' => BaseModel::generateSnowflakeId(), 'challenge_date' => $date, 'question_ids' => json_encode($ids)]);
        } catch (UniqueConstraintViolationException) {
            // otro proceso lo armó primero: se usa el suyo
        }

        return $this->db()->table('trivia_daily_challenges')->where('challenge_date', $date)->first();
    }

    private function createAttempt(string $challengeId, string $userId) : object
    {
        try {
            $this->db()->table('trivia_daily_attempts')->insert(['id' => BaseModel::generateSnowflakeId(), 'challenge_id' => $challengeId, 'user_id' => $userId, 'started_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // dos pestañas a la vez: gana la primera
        }

        return $this->attemptOf($challengeId, $userId);
    }

    // ── Internos ────────────────────────────────────────────────────────────────

    private function db() : Connection
    {
        return DB::connection('pgsql_trivia');
    }

    /** Si el tiempo de la pregunta en curso ya pasó (el jugador se fue), se registra sin responder. */
    private function expireIfOverdue(object $challenge, object $attempt) : object
    {
        if ($attempt->finished_at || ! $attempt->question_sent_ms
            || $this->now() <= (int) $attempt->question_sent_ms + $this->limitMs() + (int) config('trivia.daily.grace_ms')) {
            return $attempt;
        }

        $this->db()->transaction(function() use ($challenge, $attempt) {
            $locked = $this->db()->table('trivia_daily_attempts')->where('id', $attempt->id)->lockForUpdate()->first();
            if (! $locked->finished_at && $locked->question_sent_ms === $attempt->question_sent_ms) {
                $this->record($challenge, $locked, -1);
            }
        });

        return $this->attemptOf($challenge->id, $attempt->user_id);
    }

    private function limitMs() : int
    {
        return max(1, (int) config('trivia.daily.seconds_per_question')) * 1000;
    }

    private function now() : int
    {
        return CarbonImmutable::now()->getTimestampMs(); // sigue a Carbon::setTestNow en las pruebas
    }

    /**
     * Preguntas del día: mezcla de dificultad (fáciles primero), sin repetir las de los últimos días si el banco alcanza.
     *
     * @return list<string>
     */
    private function pickQuestions(string $date) : array
    {
        $want = max(1, (int) config('trivia.daily.questions'));
        $recent = $this->db()->table('trivia_daily_challenges')
            ->where('challenge_date', '>=', CarbonImmutable::parse($date)->subDays((int) config('trivia.daily.no_repeat_days'))->toDateString())
            ->pluck('question_ids')->flatMap(fn ($json) => json_decode($json, true))->all();

        $pool = TriviaQuestion::query()->where('is_active', true)->get(['id', 'difficulty']);
        $fresh = $pool->reject(fn ($q) => in_array((string) $q->id, $recent, true));
        if ($fresh->count() >= $want) {
            $pool = $fresh;
        }

        $chosen = collect();
        foreach (self::DIFFICULTY_MIX as $difficulty => $count) {
            $chosen = $chosen->merge($pool->where('difficulty', $difficulty)->shuffle()->take($count));
        }
        $chosen = $chosen->take($want);
        if ($chosen->count() < $want) {
            $chosen = $chosen->merge($pool->reject(fn ($q) => $chosen->contains('id', $q->id))->shuffle()->take($want - $chosen->count()));
        }

        $rank = array_flip(array_keys(self::DIFFICULTY_MIX));

        return $chosen->sortBy(fn ($q) => $rank[$q->difficulty] ?? 1)->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    }

    /** @return array<string, mixed> */
    private function questionPayload(object $challenge, object $attempt) : array
    {
        $ids = json_decode($challenge->question_ids, true);
        $question = TriviaQuestion::query()->findOrFail($ids[$attempt->current_index]);
        $deadline = (int) $attempt->question_sent_ms + $this->limitMs();

        return [
            'id' => (string) $question->id,
            'index' => (int) $attempt->current_index + 1,
            'total' => count($ids),
            'text' => $question->question_text,
            'image' => $question->image_url,
            'options' => array_values($question->options),
            'deadline_ms' => $deadline,
            'seconds_left' => max(0, (int) ceil(($deadline - $this->now()) / 1000)),
            'server_now_ms' => $this->now(),
        ];
    }

    /** Puesto del jugador entre los que terminaron el reto (mismo orden que el ranking). */
    private function rankOf(string $challengeId, object $attempt) : int
    {
        return 1 + $this->db()->table('trivia_daily_attempts')->where('challenge_id', $challengeId)->whereNotNull('finished_at')
            ->where(function($q) use ($attempt) {
                $q->where('score', '>', $attempt->score)
                    ->orWhere(fn ($q) => $q->where('score', $attempt->score)->where('correct_count', '>', $attempt->correct_count))
                    ->orWhere(fn ($q) => $q->where('score', $attempt->score)->where('correct_count', $attempt->correct_count)->where('total_time_ms', '<', $attempt->total_time_ms));
            })->count();
    }

    /** @return array<string, mixed> */
    private function record(object $challenge, object $attempt, int $option) : array
    {
        $ids = json_decode($challenge->question_ids, true);
        $question = TriviaQuestion::query()->findOrFail($ids[$attempt->current_index]);
        $limit = $this->limitMs();
        $elapsed = max(0, $this->now() - (int) $attempt->question_sent_ms);
        $late = $elapsed > $limit + (int) config('trivia.daily.grace_ms');
        $option = $late ? -1 : $option;
        $correct = ! $late && $option === (int) $question->correct_option_index;
        $time = min($elapsed, $limit);
        $points = TriviaAnswerScorer::score($correct, $time, $limit)['points'];

        $next = (int) $attempt->current_index + 1;
        $finished = $next >= count($ids);

        $this->db()->table('trivia_daily_answers')->insert([
            'id' => BaseModel::generateSnowflakeId(), 'attempt_id' => $attempt->id, 'question_id' => (string) $question->id,
            'selected_option_index' => $option, 'is_correct' => $correct, 'points' => $points, 'response_time_ms' => $time,
        ]);
        $this->db()->table('trivia_daily_attempts')->where('id', $attempt->id)->update([
            'current_index' => $next, 'question_sent_ms' => null,
            'score' => (int) $attempt->score + $points, 'correct_count' => (int) $attempt->correct_count + ($correct ? 1 : 0),
            'total_time_ms' => (int) $attempt->total_time_ms + $time, 'finished_at' => $finished ? now() : null,
        ]);

        return [
            'question_id' => (string) $question->id,
            'is_correct' => $correct,
            'timed_out' => $option === -1,
            'points' => $points,
            'correct_option_index' => (int) $question->correct_option_index,
            'explanation' => filled($question->explanation) ? (string) $question->explanation : null,
            'finished' => $finished,
            'score' => (int) $attempt->score + $points,
        ];
    }

    /** @return array{score: int, correct: int, total: int, time_ms: int} */
    private function summary(object $attempt) : array
    {
        return ['score' => (int) $attempt->score, 'correct' => (int) $attempt->correct_count, 'total' => (int) $attempt->current_index, 'time_ms' => (int) $attempt->total_time_ms];
    }
}
