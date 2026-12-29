<?php

namespace App\Console\Commands;

use App\Domains\Games\Stop\Models\StopAnswer;
use App\Domains\Games\Stop\Models\StopCategory;
use App\Domains\Games\Stop\Models\StopGame;
use App\Domains\Games\Stop\Models\StopPlayer;
use App\Domains\Games\Stop\Models\StopRoom;
use App\Domains\Games\Stop\Models\StopRound;
use App\Domains\Games\Stop\Models\StopWord;
use App\Domains\Games\Stop\Services\StopGameService;
use App\Domains\Games\Stop\Services\StopRoundService;
use App\Models\BaseModel;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\StopDictionarySeeder;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prueba de carga de Stop: varias salas jugando una ronda a la vez.
 *
 * Arma R salas con P jugadores, inicia la ronda y hace que todos escriban todas las categorías (PUT /stop/rounds/{id}/answer)
 * repartidos en una ventana, desde varios procesos en paralelo. Luego cierra y puntúa cada ronda (la parte más cara: valida
 * contra el diccionario y puntúa todas las respuestas en una transacción) y, con las rondas cerradas, cada jugador pide el
 * estado de su partida (GET /stop/games/{id}, con la revisión). Cada petición pasa por el kernel HTTP real contra MySQL y
 * Redis reales: mide la aplicación y la base de datos, NO el servidor web, la red ni Reverb.
 *
 * Las colas se simulan (los cierres se ejecutan a mano para medirlos). Solo corre con APP_ENV=testing: crea y borra
 * usuarios, salas y partidas, y vacía Redis. Nunca contra una base con datos reales.
 */
class StopLoadTestCommand extends Command
{
    protected $description = 'Prueba de carga de Stop: varias salas jugando una ronda (solo APP_ENV=testing)';
    protected $signature = 'stop:loadtest {--rooms=10 : Salas a la vez} {--players=12 : Jugadores por sala} {--categories=6 : Categorías por ronda} {--workers=4 : Procesos en paralelo} {--spread=4000 : Ventana (ms) en la que escriben} {--keep : No borrar los datos al terminar} {--worker= : (interno)} {--phase= : (interno) answer|show} {--context= : (interno)}';

    /** @var list<string> */
    private array $roomIds = [];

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

        $rooms = max(1, (int) $this->option('rooms'));
        $players = max(2, (int) $this->option('players'));
        $workers = max(1, min($rooms * $players, (int) $this->option('workers')));
        $spread = max(0, (int) $this->option('spread'));
        $categories = max(3, min(8, (int) $this->option('categories')));

        try {
            $this->info("Preparando {$rooms} salas de {$players} jugadores…");
            $plan = $this->prepare($rooms, $players, $categories);
            $total = count($plan['players']);
            $this->info("Escribiendo {$total} jugadores × {$categories} categorías con {$workers} procesos en {$spread} ms…");
            $answerRows = $this->fire('answer', $workers, $spread, $plan);

            $this->info('Cerrando y puntuando las rondas…');
            $closes = $this->fire('close', $workers, $spread, $plan);

            $this->info('Pidiendo el estado con las rondas cerradas…');
            $showRows = $this->fire('show', $workers, $spread, $plan);

            $this->report($rooms, $players, $categories, $workers, $spread, $plan, $answerRows, $closes, $showRows);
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
            $games = StopGame::withTrashed()->whereIn('room_id', $this->roomIds)->pluck('id')->all();
            $rounds = StopRound::withTrashed()->whereIn('game_id', $games)->pluck('id')->all();
            foreach (array_chunk($rounds, 200) as $chunk) {
                StopAnswer::withTrashed()->whereIn('round_id', $chunk)->forceDelete();
            }
            StopRound::withTrashed()->whereIn('id', $rounds)->forceDelete();
            StopPlayer::withTrashed()->whereIn('game_id', $games)->forceDelete();
            foreach (['stop_invitations', 'stop_integrity_signals', 'stop_game_bans'] as $table) {
                try {
                    DB::table($table)->whereIn('game_id', $games)->delete();
                } catch (Throwable) {
                }
            }
            StopGame::withTrashed()->whereIn('id', $games)->forceDelete();
            StopRoom::withTrashed()->whereIn('id', $this->roomIds)->forceDelete();
            // Las palabras desconocidas que esta prueba inventó (llevan «qzx» dentro) y quedaron pendientes de revisión.
            StopWord::withTrashed()->where('word', 'like', '%qzx%')->forceDelete();
            foreach (array_chunk($this->userIds, 500) as $chunk) {
                DB::table('model_has_roles')->whereIn('model_id', $chunk)->delete();
                User::query()->whereIn('id', $chunk)->forceDelete();
            }
            Redis::flushall();
        } catch (Throwable $e) {
            $this->warn('No se pudo borrar todo: ' . $e->getMessage());
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function countBy(array $rows) : string
    {
        $c = [];
        foreach ($rows as $r) {
            $c[$r['status']] = ($c[$r['status']] ?? 0) + 1;
        }
        ksort($c);

        return implode('  ', array_map(fn ($s, $n) => "{$s}×{$n}", array_keys($c), $c));
    }

    /**
     * Cada trabajador es un proceso nuevo de PHP (no un fork): abre sus propias conexiones, como un worker real de PHP-FPM.
     *
     * @return list<array<string, mixed>>
     */
    private function fire(string $phase, int $workers, int $spread, array $plan) : array
    {
        $dir = sys_get_temp_dir() . '/stop-loadtest-' . getmypid() . '-' . $phase;
        @mkdir($dir);
        $context = "{$dir}/context.json";
        $startAt = microtime(true) + 6.0 + $workers * 0.5;
        file_put_contents($context, json_encode(['rounds' => $plan['rounds'], 'players' => $plan['players'], 'startAt' => $startAt, 'spread' => $spread, 'workers' => $workers]));

        $procs = [];
        foreach (range(0, $workers - 1) as $w) {
            $cmd = [PHP_BINARY, base_path('artisan'), 'stop:loadtest', "--worker={$w}", "--phase={$phase}", "--context={$context}"];
            $procs[] = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$dir}/err-{$w}.txt", 'w']], $pipes);
        }
        foreach ($procs as $proc) {
            proc_close($proc);
        }

        $rows = [];
        foreach (glob("{$dir}/result-*.json") as $file) {
            $rows = array_merge($rows, json_decode((string) file_get_contents($file), true) ?: []);
        }
        foreach (glob("{$dir}/err-*.txt") as $file) {
            if (filesize($file) > 0) {
                $this->warn('Un trabajador escribió en stderr: ' . mb_substr((string) file_get_contents($file), 0, 300));
            }
        }
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);

        return $rows;
    }

    /** @return array{players: list<array<string, mixed>>, rounds: list<string>} */
    private function prepare(int $rooms, int $players, int $categories) : array
    {
        Redis::flushall();
        Queue::fake(); // los cierres de ronda y los bots se ejecutan a mano: no hay trabajadores de cola en la prueba
        $role = Role::where('name', 'player')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'player', 'guard_name' => 'web', 'prefix' => 'PLAYER', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }

        // El diccionario real (mismas palabras y categorías que producción). Si la base de pruebas no lo tiene, se carga y se deja.
        if (StopCategory::query()->where('is_active', true)->count() < $categories + 2) {
            $this->info('Cargando el diccionario de Stop en la base de pruebas…');
            (new StopDictionarySeeder)->run();
        }

        $password = bcrypt('x');
        $plan = ['players' => [], 'rounds' => []];
        $games = app(StopGameService::class);

        foreach (range(1, $rooms) as $r) {
            $host = null;
            $members = [];
            foreach (range(1, $players) as $n) {
                $user = User::factory()->create(['password' => $password]);
                $user->assignRole('player');
                $this->userIds[] = (string) $user->id;
                $members[] = (string) $user->id;
                $host ??= $user;
            }

            $room = StopRoom::create([
                'code' => strtoupper(Str::random(8)), 'title' => "Carga {$r}", 'host_id' => $host->id, 'locale' => 'es', 'visibility' => 'private',
                'max_players' => max(2, $players), 'rounds_count' => 1, 'categories_per_round' => $categories, 'round_seconds' => 120, 'grace_seconds' => 5,
            ]);
            $this->roomIds[] = (string) $room->id;
            $game = $games->createGame($room);
            foreach ($members as $id) {
                $games->join($game, $id);
            }
            // El reloj arranca ya (sin la cuenta regresiva): las respuestas se aceptan desde el primer segundo.
            $round = $games->start($game, now()->subSeconds(10));
            $plan['rounds'][] = (string) $round->id;

            $letter = mb_strtolower($round->letter);
            $pool = [];
            foreach ($round->category_ids as $categoryId) {
                $pool[(string) $categoryId] = StopWord::query()->where(['locale' => 'es', 'status' => 'approved', 'category_id' => $categoryId, 'letter' => $round->letter])->limit(60)->pluck('word')->all();
            }

            foreach ($members as $id) {
                $answers = [];
                foreach ($pool as $categoryId => $words) {
                    // 70 % palabras del diccionario (muchas se repiten entre jugadores: puntos compartidos) y 30 % inventadas.
                    $text = ($words && mt_rand(1, 100) <= 70) ? $words[array_rand($words)] : $letter . 'qzx' . Str::lower(Str::random(5));
                    $answers[] = [(string) $categoryId, $text];
                }
                $plan['players'][] = ['user' => $id, 'game' => (string) $game->id, 'round' => (string) $round->id, 'answers' => $answers];
            }
        }

        return $plan;
    }

    /**
     * @param array{players: list<array<string, mixed>>, rounds: list<string>} $plan
     * @param list<array<string, mixed>>                                       $answerRows
     * @param list<array<string, mixed>>                                       $closes
     * @param list<array<string, mixed>>                                       $showRows
     */
    private function report(int $rooms, int $players, int $categories, int $workers, int $spread, array $plan, array $answerRows, array $closes, array $showRows) : void
    {
        $pct = function(array $values, float $p) : float {
            sort($values);

            return $values === [] ? 0 : round($values[(int) min(count($values) - 1, floor(count($values) * $p))], 1);
        };
        $line = fn (array $rows) => $pct(array_column($rows, 'ms'), 0.50) . ' / ' . $pct(array_column($rows, 'ms'), 0.95) . ' / ' . $pct(array_column($rows, 'ms'), 0.99) . ' / ' . $pct(array_column($rows, 'ms'), 1.0);
        $okRows = fn (array $rows) => array_values(array_filter($rows, fn ($r) => $r['status'] === 200));
        $avg = fn (array $rows, string $key) => $rows === [] ? 0 : round(array_sum(array_column($rows, $key)) / count($rows), 1);
        $errors = function(array $rows) : string {
            $e = [];
            foreach ($rows as $r) {
                if ($r['error']) {
                    $e[$r['error']] = ($e[$r['error']] ?? 0) + 1;
                }
            }
            arsort($e);

            return implode("\n", array_map(fn ($m, $c) => "{$c}× {$m}", array_keys(array_slice($e, 0, 3, true)), array_slice($e, 0, 3, true))) ?: '—';
        };

        $expected = count($plan['players']) * $categories;
        $stored = StopAnswer::query()->whereIn('round_id', $plan['rounds'])->count();
        $okA = $okRows($answerRows);
        $okS = $okRows($showRows);
        $closeMs = array_column($closes, 'ms');
        $closeFailed = count(array_filter($closes, fn ($c) => $c['status'] !== 200));
        $scored = StopAnswer::query()->whereIn('round_id', $plan['rounds'])->where('status', '!=', 'pending')->count();
        $closed = StopRound::query()->whereIn('id', $plan['rounds'])->where('status', 'closed')->count();
        $spanA = $answerRows === [] ? 0 : max(0.001, max(array_map(fn ($r) => $r['late_ms'] + $r['ms'], $answerRows)) / 1000);

        $this->newLine();
        $this->table(['Métrica', 'Valor'], [
            ['Salas × jugadores × categorías / procesos / ventana', "{$rooms} × {$players} × {$categories} / {$workers} / {$spread} ms"],
            ['ESCRIBIR: aceptadas (200)', count($okA) . ' de ' . count($answerRows) . " (esperadas {$expected})"],
            ['ESCRIBIR: por estado', $this->countBy($answerRows)],
            ['ESCRIBIR: errores más frecuentes', $errors($answerRows)],
            ['ESCRIBIR: latencia p50 / p95 / p99 / máx (ms)', $line($answerRows)],
            ['ESCRIBIR: consultas por respuesta (MySQL)', (string) $avg($okA, 'my')],
            ['ESCRIBIR: rendimiento sostenido (resp/s)', (string) round(count($answerRows) / max($spanA, $spread / 1000), 1)],
            ['Respuestas guardadas', "{$stored} (esperadas {$expected})"],
            ['CERRAR: rondas cerradas', "{$closed} de " . count($plan['rounds'])],
            ['CERRAR (en paralelo): tiempo por ronda p50 / p95 / máx (ms)', $pct($closeMs, 0.50) . ' / ' . $pct($closeMs, 0.95) . ' / ' . $pct($closeMs, 1.0)],
            ['CERRAR: fallos (interbloqueos, esperas)', $closeFailed . ($closeFailed ? "\n" . $errors($closes) : '')],
            ['CERRAR: respuestas puntuadas', "{$scored} de {$stored}"],
            ['ESTADO: aceptadas (200)', count($okS) . ' de ' . count($showRows) . ' · ' . $this->countBy($showRows)],
            ['ESTADO: errores más frecuentes', $errors($showRows)],
            ['ESTADO: latencia p50 / p95 / p99 / máx (ms)', $line($showRows)],
            ['ESTADO: consultas por petición (MySQL)', (string) $avg($okS, 'my')],
        ]);

        if ($stored !== $expected || $closed !== count($plan['rounds']) || $scored !== $stored) {
            $this->error('INCONSISTENCIA: faltan respuestas guardadas, rondas sin cerrar o respuestas sin puntuar.');
        }
    }

    private function runWorker() : int
    {
        $ctx = json_decode((string) file_get_contents((string) $this->option('context')), true);
        $w = (int) $this->option('worker');
        $out = dirname((string) $this->option('context')) . "/result-{$w}.json";
        Queue::fake();
        $this->work((string) $this->option('phase'), $w, (int) $ctx['workers'], (int) $ctx['spread'], (float) $ctx['startAt'], $ctx['players'], $out, $ctx['rounds']);

        return self::SUCCESS;
    }

    /** @param list<array<string, mixed>> $players */
    private function work(string $phase, int $w, int $workers, int $spread, float $startAt, array $players, string $out, array $rounds = []) : void
    {
        if ($phase === 'close') {
            $this->workClose($w, $workers, $startAt, $rounds, $out);

            return;
        }

        $queries = [];
        $current = 0;
        DB::listen(function($q) use (&$queries, &$current) : void {
            $queries[$current][$q->connectionName] = ($queries[$current][$q->connectionName] ?? 0) + 1;
        });

        // Un «evento» es una petición: en la fase de escritura, una por categoría (el jugador escribe una detrás de otra).
        $events = [];
        foreach ($players as $i => $p) {
            if ($i % $workers !== $w) {
                continue;
            }
            $base = $startAt + 0.45 + mt_rand(0, $spread) / 1000;
            if ($phase === 'answer') {
                foreach ($p['answers'] as $k => [$categoryId, $text]) {
                    $events[] = ['user' => $p['user'], 'at' => $base + $k * 0.35, 'method' => 'PUT', 'uri' => "/stop/rounds/{$p['round']}/answer", 'body' => ['category_id' => $categoryId, 'text' => $text]];
                }
            } else {
                $events[] = ['user' => $p['user'], 'at' => $base, 'method' => 'GET', 'uri' => "/stop/games/{$p['game']}", 'body' => null];
            }
        }
        usort($events, fn ($a, $b) => $a['at'] <=> $b['at']);

        $users = User::query()->whereIn('id', array_unique(array_column($events, 'user')))->get()->keyBy(fn ($u) => (string) $u->id);
        config(['app.debug' => true, 'stop.enabled' => true]); // Stop viene apagado por defecto: la prueba lo enciende solo en este proceso
        $kernel = app(HttpKernel::class);
        $rows = [];

        foreach ($events as $n => $e) {
            $wait = $e['at'] - microtime(true);
            if ($wait > 0) {
                usleep((int) ($wait * 1_000_000));
            }
            $current = $n;
            Auth::guard('web')->setUser($users[$e['user']]);
            $request = Request::create($e['uri'], $e['method'], [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $e['body'] ? json_encode($e['body']) : null);

            $t = microtime(true);
            $error = null;

            try {
                $response = $kernel->handle($request);
                $status = $response->getStatusCode();
                if ($status !== 200) {
                    $error = mb_substr((string) (json_decode((string) $response->getContent(), true)['message'] ?? 'sin mensaje'), 0, 160);
                }
            } catch (Throwable $ex) {
                $status = 599;
                $error = mb_substr($ex::class . ': ' . $ex->getMessage(), 0, 160);
            }
            $rows[] = ['status' => $status, 'error' => $error, 'ms' => (microtime(true) - $t) * 1000, 'late_ms' => max(0, (microtime(true) - $e['at']) * 1000), 'my' => $queries[$n]['mysql'] ?? 0];
        }

        file_put_contents($out, json_encode($rows));
    }

    /**
     * Cierra y puntúa las rondas que le tocan a este proceso, todos a la vez (como varios trabajadores de la cola cuando
     * vencen muchas salas juntas). Los interbloqueos y las esperas por bloqueo salen aquí.
     *
     * @param list<string> $rounds
     */
    private function workClose(int $w, int $workers, float $startAt, array $rounds, string $out) : void
    {
        $rows = [];
        $wait = $startAt + 0.45 - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
        foreach ($rounds as $i => $roundId) {
            if ($i % $workers !== $w) {
                continue;
            }
            $t = microtime(true);
            $error = null;
            $status = 200;

            try {
                app(StopRoundService::class)->closeRound($roundId, now()->addMinutes(30));
            } catch (Throwable $ex) {
                $status = 599;
                $error = mb_substr($ex::class . ': ' . $ex->getMessage(), 0, 160);
            }
            $rows[] = ['status' => $status, 'error' => $error, 'ms' => (microtime(true) - $t) * 1000, 'late_ms' => 0, 'my' => 0];
        }
        file_put_contents($out, json_encode($rows));
    }
}
