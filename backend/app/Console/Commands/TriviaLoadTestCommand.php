<?php

namespace App\Console\Commands;

use App\Domains\Games\Trivia\Actions\JoinRoomAction;
use App\Domains\Games\Trivia\Actions\StartGameAction;
use App\Domains\Games\Trivia\Contracts\GameStateRepositoryInterface;
use App\Domains\Games\Trivia\Models\TriviaQuestion;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Models\BaseModel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prueba de carga de la ruta de respuesta de Trivia (POST /trivia-game/game/{id}/answer).
 *
 * Arma una sala con N jugadores, inicia la partida y hace que todos respondan la primera pregunta repartidos en una
 * ventana (`--spread`), desde varios procesos en paralelo (`--workers`). Cada petición pasa por el kernel HTTP real
 * (middleware, límites de uso, autorización y controlador) contra PostgreSQL y Redis reales: mide la aplicación y la
 * base de datos, NO el servidor web ni la red (no hay PHP-FPM ni Nginx en medio).
 *
 * Solo corre con APP_ENV=testing: crea y borra usuarios, sala y partida, y en ese entorno no hay verificación CSRF.
 * Nunca contra una base con datos reales.
 */
class TriviaLoadTestCommand extends Command
{
    protected $description = 'Prueba de carga de la ruta de respuesta de Trivia (solo APP_ENV=testing)';
    protected $signature = 'trivia:loadtest {--players=200 : Jugadores en la sala} {--workers=4 : Procesos en paralelo} {--spread=3000 : Ventana (ms) en la que responden} {--keep : No borrar los datos al terminar} {--worker= : (interno) índice del proceso trabajador} {--context= : (interno) archivo con los datos de la partida}';

    private ?string $gameId = null;

    /** @var list<string> */
    private array $questionIds = [];

    private ?string $roomId = null;

    /** @var list<string> */
    private array $sample = [];

    /** @var list<string> */
    private array $userIds = [];

    public function handle() : int
    {
        if (! app()->environment('testing')) {
            $this->error('Solo corre con APP_ENV=testing (crea y borra datos; nunca contra una base real).');

            return self::FAILURE;
        }
        if ($this->option('worker') !== null) {
            return $this->runWorker();
        }

        $players = max(2, (int) $this->option('players'));
        $workers = max(1, min($players, (int) $this->option('workers')));
        $spread = max(0, (int) $this->option('spread'));

        try {
            $this->info("Preparando sala con {$players} jugadores…");
            $questionId = $this->prepare($players);
            $this->info("Respondiendo con {$workers} procesos en una ventana de {$spread} ms…");
            $results = $this->fire($workers, $spread, $questionId);
            $this->report($results, $players, $workers, $spread, $questionId);
        } finally {
            if (! $this->option('keep')) {
                $this->cleanup();
            }
        }

        return self::SUCCESS;
    }

    private function cleanup() : void
    {
        try {
            $pg = DB::connection('pgsql_trivia');
            if ($this->gameId) {
                foreach (['trivia_answers', 'trivia_scores', 'trivia_game_questions', 'trivia_power_up_uses'] as $table) {
                    try {
                        $pg->table($table)->where('game_id', $this->gameId)->delete();
                    } catch (Throwable) {
                    }
                }
                $pg->table('trivia_games')->where('id', $this->gameId)->delete();
            }
            if ($this->roomId) {
                $pg->table('trivia_participants')->where('room_id', $this->roomId)->delete();
                $pg->table('trivia_rooms')->where('id', $this->roomId)->delete();
            }
            if ($this->questionIds) {
                $pg->table('trivia_questions')->whereIn('id', $this->questionIds)->delete();
            }
            foreach (array_chunk($this->userIds, 500) as $chunk) {
                DB::table('model_has_roles')->whereIn('model_id', $chunk)->delete();
                User::query()->whereIn('id', $chunk)->forceDelete();
            }
            Redis::flushall();
        } catch (Throwable $e) {
            $this->warn('No se pudo borrar todo: ' . $e->getMessage());
        }
    }

    /**
     * Cada trabajador es un proceso nuevo de PHP (no un fork): abre sus propias conexiones a Redis y a las bases, como
     * un worker real de PHP-FPM. Un fork compartiría los sockets con el padre y mezclaría las respuestas.
     *
     * @return array<string, mixed>
     */
    private function fire(int $workers, int $spread, string $questionId) : array
    {
        $dir = sys_get_temp_dir() . '/trivia-loadtest-' . getmypid();
        @mkdir($dir);
        $context = "{$dir}/context.json";
        $startAt = microtime(true) + 6.0 + $workers * 0.5; // da tiempo a que arranquen todos antes de la primera respuesta
        file_put_contents($context, json_encode(['game' => $this->gameId, 'question' => $questionId, 'users' => $this->userIds, 'startAt' => $startAt, 'spread' => $spread, 'workers' => $workers]));

        $procs = [];
        foreach (range(0, $workers - 1) as $w) {
            $cmd = [PHP_BINARY, base_path('artisan'), 'trivia:loadtest', "--worker={$w}", "--context={$context}"];
            $procs[] = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$dir}/err-{$w}.txt", 'w']], $pipes);
        }
        foreach ($procs as $proc) {
            proc_close($proc);
        }

        $rows = [];
        foreach (glob("{$dir}/result-*.json") as $file) {
            $rows = array_merge($rows, json_decode((string) file_get_contents($file), true) ?: []);
        }
        $this->sample = json_decode((string) @file_get_contents("{$dir}/sample.json"), true) ?: [];
        foreach (glob("{$dir}/err-*.txt") as $file) {
            if (filesize($file) > 0) {
                $this->warn('Un trabajador escribió en stderr: ' . mb_substr((string) file_get_contents($file), 0, 300));
            }
        }
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);

        return ['rows' => $rows, 'startAt' => $startAt];
    }

    private function prepare(int $players) : string
    {
        Redis::flushall();
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }

        $this->questionIds[] = (string) TriviaQuestion::create(['question_text' => 'Carga: ¿1+1?', 'options' => ['1', '2', '3', '4'], 'correct_option_index' => 1, 'time_limit_seconds' => 30, 'is_active' => true, 'category' => 'loadtest'])->id;
        $room = TriviaRoom::create(['code' => 'LT' . strtoupper(Str::random(4)), 'title' => 'Prueba de carga', 'host_id' => '1', 'status' => 'waiting', 'max_players' => max(1000, $players), 'question_count' => 1, 'time_per_question' => 30]);
        $this->roomId = (string) $room->id;

        $password = bcrypt('x'); // un solo hash: bcrypt por usuario tardaría minutos
        foreach (range(1, $players) as $n) {
            $user = User::factory()->create(['password' => $password]);
            $user->assignRole('player');
            $this->userIds[] = (string) $user->id;
            app(JoinRoomAction::class)->execute($this->roomId, (string) $user->id, "Carga {$n}");
        }

        $this->gameId = app(StartGameAction::class)->execute($this->roomId, null, [])->gameId;

        return (string) app(GameStateRepositoryInterface::class)->getCurrentQuestion($this->gameId)['question_id'];
    }

    /** @param array<string, mixed> $results */
    private function report(array $results, int $players, int $workers, int $spread, string $questionId) : void
    {
        $rows = collect($results['rows']);
        $ok = $rows->where('status', 200);
        $ms = $ok->pluck('ms')->sort()->values();
        $pct = fn (float $p) => $ms->isEmpty() ? 0 : round($ms[(int) min($ms->count() - 1, floor($ms->count() * $p))], 1);

        $db = DB::connection('pgsql_trivia');
        $stored = $db->table('trivia_answers')->where('game_id', $this->gameId)->where('question_id', $questionId)->count();
        $scores = $db->table('trivia_scores')->where('game_id', $this->gameId)->count();
        $state = app(GameStateRepositoryInterface::class)->getCurrentQuestion($this->gameId);
        $span = $rows->isEmpty() ? 0 : max(0.001, $rows->max(fn ($r) => $r['late_ms'] + $r['ms']) / 1000);

        $this->newLine();
        $this->table(['Métrica', 'Valor'], [
            ['Jugadores / procesos / ventana', "{$players} / {$workers} / {$spread} ms"],
            ['Respuestas aceptadas (200)', $ok->count() . ' de ' . $rows->count()],
            ['Por estado', $rows->countBy('status')->map(fn ($c, $s) => "{$s}×{$c}")->implode('  ')],
            ['Errores más frecuentes', $rows->whereNotNull('error')->countBy('error')->sortDesc()->take(3)->map(fn ($c, $e) => "{$c}× {$e}")->implode("\n") ?: '—'],
            ['Guardadas en trivia_answers', "{$stored} (esperadas {$ok->count()})"],
            ['Filas en trivia_scores', (string) $scores],
            ['Pregunta cerrada al terminar', empty($state['closed_at_ms']) ? 'no' : 'sí'],
            ['Latencia p50 / p95 / p99 / máx (ms)', $pct(0.50) . ' / ' . $pct(0.95) . ' / ' . $pct(0.99) . ' / ' . ($ms->isEmpty() ? 0 : round($ms->last(), 1))],
            ['Consultas por respuesta (Postgres / MySQL)', round($ok->avg('pg'), 1) . ' / ' . round($ok->avg('my'), 1)],
            ['Tiempo en base por respuesta (ms)', (string) round($ok->avg('dbms'), 1)],
            ['Retraso medio sobre lo programado (ms)', (string) round($rows->avg('late_ms'), 1)],
            ['Rendimiento sostenido (resp/s)', (string) round($rows->count() / max($span, $spread / 1000), 1)],
        ]);

        if ($this->sample) {
            $this->line("\nConsultas de UNA respuesta (la primera de un proceso):");
            foreach ($this->sample as $i => $sql) {
                $this->line('  ' . ($i + 1) . '. ' . $sql);
            }
        }

        if ($stored !== $ok->count()) {
            $this->error('INCONSISTENCIA: hay respuestas aceptadas que no se guardaron (o guardadas de más).');
        }
    }

    private function runWorker() : int
    {
        $ctx = json_decode((string) file_get_contents((string) $this->option('context')), true);
        $this->gameId = $ctx['game'];
        $this->userIds = $ctx['users'];
        $this->worker((int) $this->option('worker'), (int) $ctx['workers'], (int) $ctx['spread'], $ctx['question'], (float) $ctx['startAt'], dirname((string) $this->option('context')) . '/result-' . (int) $this->option('worker') . '.json');

        return self::SUCCESS;
    }

    private function worker(int $w, int $workers, int $spread, string $questionId, float $startAt, string $out) : void
    {
        $queries = [];
        $sample = [];
        $current = 0;
        DB::listen(function($q) use (&$queries, &$current, &$sample) : void {
            if ($current === 0) {
                $sample[] = $q->connectionName . ' ' . round($q->time, 1) . 'ms  ' . mb_substr(preg_replace('/\s+/', ' ', $q->sql), 0, 150);
            }
            $queries[$current][$q->connectionName] = ($queries[$current][$q->connectionName] ?? 0) + 1;
            $queries[$current]['ms'] = ($queries[$current]['ms'] ?? 0) + $q->time;
        });

        $mine = [];
        foreach ($this->userIds as $i => $id) {
            if ($i % $workers === $w) {
                $mine[] = ['id' => $id, 'at' => $startAt + (0.45 + mt_rand(0, $spread) / 1000)];
            }
        }
        usort($mine, fn ($a, $b) => $a['at'] <=> $b['at']);
        $users = User::query()->whereIn('id', array_column($mine, 'id'))->get()->keyBy(fn ($u) => (string) $u->id);
        config(['app.debug' => true]); // los 500 devuelven su mensaje: se resume abajo qué falló
        $kernel = app(HttpKernel::class);
        $rows = [];

        foreach ($mine as $n => $player) {
            $wait = $player['at'] - microtime(true);
            if ($wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }
            $current = $n;
            Auth::guard('web')->setUser($users[$player['id']]);
            $request = Request::create("/trivia-game/game/{$this->gameId}/answer", 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode([
                'question_id' => $questionId, 'selected_option_index' => $n % 4, 'response_time_ms' => 1000,
            ]));

            $t = microtime(true);

            $error = null;

            try {
                $response = $kernel->handle($request);
                $status = $response->getStatusCode();
                if ($status !== 200) {
                    $error = mb_substr((string) (json_decode((string) $response->getContent(), true)['message'] ?? 'sin mensaje'), 0, 160);
                }
            } catch (Throwable $e) {
                $status = 599;
                $error = mb_substr($e::class . ': ' . $e->getMessage(), 0, 160);
            }
            $rows[] = ['status' => $status, 'error' => $error, 'ms' => (microtime(true) - $t) * 1000, 'late_ms' => max(0, (microtime(true) - $player['at']) * 1000),
                'pg' => $queries[$n]['pgsql_trivia'] ?? 0, 'my' => $queries[$n]['mysql'] ?? 0, 'dbms' => $queries[$n]['ms'] ?? 0];
        }

        file_put_contents($out, json_encode($rows));
        if ($w === 0) {
            file_put_contents(dirname($out) . '/sample.json', json_encode($sample));
        }
    }
}
