<?php

declare(strict_types=1);

namespace App\Domains\Games\Trivia\Services;

use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Models\BaseModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Práctica de Trivia contra bots: el jugador responde preguntas del banco y compite con tres rivales simulados.
 *
 * Todo lo decide el servidor: reparte las preguntas de una en una, mide el tiempo y simula a los bots. Lo que hace cada
 * bot en cada pregunta sale de una semilla (partida + pregunta + bot), así que recargar la página no cambia su resultado
 * y nadie puede «reintentar» una pregunta para ver otro. No pasa por el motor de salas ni toca estadísticas, premios o
 * señales anti-trampa, y no da XP.
 */
final class TriviaPracticeService
{
    public const LEVELS = ['easy', 'medium', 'hard'];

    /** Rivales: nombre y ajuste de acierto respecto al nivel. */
    private const BOTS = [
        ['name' => 'Bot Lía', 'accuracy' => -0.1],
        ['name' => 'Bot Max', 'accuracy' => 0.0],
        ['name' => 'Bot Nova', 'accuracy' => 0.1],
    ];

    /** Los bots aciertan más las fáciles y menos las difíciles. */
    private const DIFFICULTY_FACTOR = ['easy' => 1.12, 'medium' => 1.0, 'hard' => 0.8];

    public static function enabled() : bool
    {
        return (bool) config('trivia.practice.enabled');
    }

    /**
     * Registra la respuesta a la pregunta en curso y devuelve su resultado, lo que hizo cada bot y la clasificación.
     *
     * @return array<string, mixed>|null null si no hay pregunta en curso o no es esa
     */
    public function answer(string $userId, string $questionId, int $option) : ?array
    {
        $run = $this->latestRun($userId);
        if (! $run) {
            return null;
        }

        return $this->db()->transaction(function() use ($run, $questionId, $option) {
            $locked = $this->db()->table('trivia_practice_runs')->where('id', $run->id)->lockForUpdate()->first();
            $ids = json_decode($locked->question_ids, true);
            if ($locked->finished_at || ! $locked->question_sent_ms || ($ids[$locked->current_index] ?? null) !== $questionId) {
                return null;
            }

            return $this->record($locked, $option);
        });
    }

    /**
     * Entrega la pregunta que toca y arranca su tiempo. Idempotente: pedirla con la pregunta ya en curso devuelve la
     * misma, con el tiempo que le queda.
     *
     * @return array<string, mixed>|null null si no hay partida en curso
     */
    public function begin(string $userId) : ?array
    {
        $run = $this->latestRun($userId);
        if (! $run || $run->finished_at) {
            return null;
        }

        return $this->db()->transaction(function() use ($run) {
            $locked = $this->db()->table('trivia_practice_runs')->where('id', $run->id)->lockForUpdate()->first();
            if ($locked->finished_at) {
                return null;
            }
            if (! $locked->question_sent_ms) {
                $locked->question_sent_ms = $this->now();
                $this->db()->table('trivia_practice_runs')->where('id', $locked->id)->update(['question_sent_ms' => $locked->question_sent_ms]);
            }

            return $this->questionPayload($locked);
        });
    }

    /**
     * Empieza una partida nueva (la que estuviera a medias se marca abandonada y sigue contando para el tope diario). Null si no hay preguntas suficientes, el
     * nivel no existe o se alcanzó el tope del día.
     */
    public function start(string $userId, string $level) : ?string
    {
        if (! self::enabled() || ! in_array($level, self::LEVELS, true) || $this->runsToday($userId) >= (int) config('trivia.practice.max_per_day')) {
            return null;
        }

        $ids = $this->pickQuestions($userId);
        if (count($ids) < max(1, (int) config('trivia.practice.questions'))) {
            return null;
        }

        $id = BaseModel::generateSnowflakeId();
        $this->db()->transaction(function() use ($userId, $level, $ids, $id) : void {
            $this->db()->table('trivia_practice_runs')->where('user_id', $userId)->whereNull('finished_at')->whereNull('abandoned_at')->update(['abandoned_at' => now()]);
            $this->db()->table('trivia_practice_runs')->insert(['id' => $id, 'user_id' => $userId, 'level' => $level, 'question_ids' => json_encode($ids), 'created_at' => now()]);
        });

        return (string) $id;
    }

    /**
     * Estado para la pantalla: la última partida del jugador (en curso o terminada) o nada si aún no ha jugado.
     *
     * @return array<string, mixed>
     */
    public function state(string $userId) : array
    {
        if (! self::enabled()) {
            return ['available' => false, 'reason' => 'disabled'];
        }

        $run = $this->latestRun($userId);
        if ($run) {
            $run = $this->expireIfOverdue($run);
        }

        $base = [
            'available' => true,
            'seconds' => (int) config('trivia.practice.seconds_per_question'),
            'questions' => (int) config('trivia.practice.questions'),
            'runs_left_today' => max(0, (int) config('trivia.practice.max_per_day') - $this->runsToday($userId)),
        ];

        if (! $run) {
            return $base + ['status' => 'none'];
        }

        return $base + [
            'status' => $run->finished_at ? 'finished' : ($run->question_sent_ms ? 'playing' : 'between'),
            'level' => $run->level,
            'answered' => (int) $run->current_index,
            'total' => count(json_decode($run->question_ids, true)),
            'question' => ! $run->finished_at && $run->question_sent_ms ? $this->questionPayload($run) : null,
            'standings' => $this->standings($run, (int) $run->current_index),
            'summary' => $run->finished_at ? ['score' => (int) $run->score, 'correct' => (int) $run->correct_count, 'time_ms' => (int) $run->total_time_ms] : null,
        ];
    }

    /** @return array{is_correct: bool, points: int, time_ms: int} */
    private function botAnswer(object $run, TriviaQuestion $question, int $bot, int $index) : array
    {
        $level = config('trivia.practice.levels.' . $run->level) ?? config('trivia.practice.levels.medium');
        $limit = $this->limitMs();
        $seed = "{$run->id}|{$question->id}|{$bot}";

        $accuracy = ($level['accuracy'] + self::BOTS[$bot]['accuracy'] * 0.5) * (self::DIFFICULTY_FACTOR[$question->difficulty] ?? 1.0);
        $correct = $this->unit($seed . '|c') < min(0.97, max(0.05, $accuracy));

        // Tiempo: alrededor de la fracción del plazo que marca el nivel, con variación; los fallos tardan algo más.
        $fraction = $level['speed'] * (0.6 + 0.8 * $this->unit($seed . '|t')) * ($correct ? 1.0 : 1.25);
        $time = (int) max(1200, min($limit * 0.95, $limit * $fraction));

        return ['is_correct' => $correct, 'points' => TriviaAnswerScorer::score($correct, $time, $limit)['points'], 'time_ms' => $time];
    }

    /** @return list<array{name: string, is_correct: bool, points: int, time_ms: int}> */
    private function botAnswers(object $run, TriviaQuestion $question, int $index) : array
    {
        return array_map(fn ($bot) => ['name' => self::BOTS[$bot]['name']] + $this->botAnswer($run, $question, $bot, $index), array_keys(self::BOTS));
    }

    // ── Internos ────────────────────────────────────────────────────────────────

    private function db() : Connection
    {
        return DB::connection('pgsql_trivia');
    }

    /** Si el tiempo de la pregunta en curso ya pasó (el jugador se fue), se registra sin responder. */
    private function expireIfOverdue(object $run) : object
    {
        if ($run->finished_at || ! $run->question_sent_ms
            || $this->now() <= (int) $run->question_sent_ms + $this->limitMs() + (int) config('trivia.practice.grace_ms')) {
            return $run;
        }

        $this->db()->transaction(function() use ($run) : void {
            $locked = $this->db()->table('trivia_practice_runs')->where('id', $run->id)->lockForUpdate()->first();
            if (! $locked->finished_at && $locked->question_sent_ms === $run->question_sent_ms) {
                $this->record($locked, -1);
            }
        });

        return $this->latestRun((string) $run->user_id);
    }

    private function latestRun(string $userId) : ?object
    {
        return $this->db()->table('trivia_practice_runs')->where('user_id', $userId)->whereNull('abandoned_at')->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private function limitMs() : int
    {
        return max(1, (int) config('trivia.practice.seconds_per_question')) * 1000;
    }

    private function now() : int
    {
        return CarbonImmutable::now()->getTimestampMs(); // sigue a Carbon::setTestNow en las pruebas
    }

    /** @return list<string> */
    private function pickQuestions(string $userId) : array
    {
        $want = max(1, (int) config('trivia.practice.questions'));
        $recent = $this->db()->table('trivia_practice_runs')->where('user_id', $userId)->orderByDesc('created_at')
            ->limit((int) config('trivia.practice.no_repeat_runs'))->pluck('question_ids')->flatMap(fn ($json) => json_decode($json, true))->all();

        $pool = TriviaQuestion::query()->where('is_active', true)->inRandomOrder()->limit(400)->pluck('id')->map(fn ($id) => (string) $id);
        $fresh = $pool->reject(fn ($id) => in_array($id, $recent, true));

        return ($fresh->count() >= $want ? $fresh : $pool)->take($want)->values()->all();
    }

    /** @return array<string, mixed> */
    private function questionPayload(object $run) : array
    {
        $ids = json_decode($run->question_ids, true);
        $question = TriviaQuestion::query()->findOrFail($ids[$run->current_index]);
        $deadline = (int) $run->question_sent_ms + $this->limitMs();

        return [
            'id' => (string) $question->id,
            'index' => (int) $run->current_index + 1,
            'total' => count($ids),
            'text' => $question->question_text,
            'image' => $question->image_url,
            'options' => array_values($question->options),
            'deadline_ms' => $deadline,
            'seconds_left' => max(0, (int) ceil(($deadline - $this->now()) / 1000)),
            'server_now_ms' => $this->now(),
        ];
    }

    /** @return array<string, mixed> */
    private function record(object $run, int $option) : array
    {
        $ids = json_decode($run->question_ids, true);
        $question = TriviaQuestion::query()->findOrFail($ids[$run->current_index]);
        $limit = $this->limitMs();
        $elapsed = max(0, $this->now() - (int) $run->question_sent_ms);
        $late = $elapsed > $limit + (int) config('trivia.practice.grace_ms');
        $option = $late ? -1 : $option;
        $correct = ! $late && $option === (int) $question->correct_option_index;
        $time = min($elapsed, $limit);
        $points = TriviaAnswerScorer::score($correct, $time, $limit)['points'];

        $next = (int) $run->current_index + 1;
        $finished = $next >= count($ids);
        $run->score = (int) $run->score + $points;

        $this->db()->table('trivia_practice_runs')->where('id', $run->id)->update([
            'current_index' => $next, 'question_sent_ms' => null, 'score' => $run->score,
            'correct_count' => (int) $run->correct_count + ($correct ? 1 : 0), 'total_time_ms' => (int) $run->total_time_ms + $time,
            'finished_at' => $finished ? now() : null,
        ]);
        $run->current_index = $next;

        $standings = $this->standings($run, $next);

        return [
            'question_id' => (string) $question->id,
            'is_correct' => $correct,
            'timed_out' => $option === -1,
            'points' => $points,
            'correct_option_index' => (int) $question->correct_option_index,
            'explanation' => filled($question->explanation) ? (string) $question->explanation : null,
            'finished' => $finished,
            'score' => (int) $run->score,
            'bots' => $this->botAnswers($run, $question, $next - 1),
            'standings' => $standings,
            'position' => $finished ? 1 + count(array_filter($standings, fn ($s) => ! $s['is_you'] && $s['score'] > $run->score)) : null,
        ];
    }

    private function runsToday(string $userId) : int
    {
        return $this->db()->table('trivia_practice_runs')->where('user_id', $userId)->where('created_at', '>=', CarbonImmutable::now()->startOfDay())->count();
    }

    /**
     * Clasificación tras `$answered` preguntas: el jugador y los tres bots.
     *
     * @return list<array{name: string, score: int, is_you: bool}>
     */
    private function standings(object $run, int $answered) : array
    {
        $ids = json_decode($run->question_ids, true);
        $questions = TriviaQuestion::query()->whereIn('id', array_slice($ids, 0, $answered))->get()->keyBy(fn ($q) => (string) $q->id);

        $rows = [['name' => 'Tú', 'score' => (int) $run->score, 'is_you' => true]];
        foreach (self::BOTS as $bot => $_) {
            $score = 0;
            for ($i = 0; $i < $answered; $i++) {
                $score += $this->botAnswer($run, $questions[$ids[$i]], $bot, $i)['points'];
            }
            $rows[] = ['name' => self::BOTS[$bot]['name'], 'score' => $score, 'is_you' => false];
        }
        usort($rows, fn ($a, $b) => $b['score'] <=> $a['score']); // empate: estable, el jugador va primero

        return $rows;
    }

    /** Número estable en [0, 1) derivado de un texto: la misma semilla da siempre lo mismo. */
    private function unit(string $seed) : float
    {
        return hexdec(substr(md5($seed), 0, 8)) / 0x100000000;
    }
}
