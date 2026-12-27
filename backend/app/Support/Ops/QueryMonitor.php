<?php

declare(strict_types=1);

namespace App\Support\Ops;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Instrumentación de base de datos: deja en el log las consultas lentas y las peticiones con demasiadas consultas.
 *
 * Qué NO guarda: los valores enlazados (`bindings`). Pueden ser correos, teléfonos o importes de usuarios; para
 * localizar la consulta basta el SQL con `?`, el tiempo y el origen (ruta, comando o job). Para ver los valores
 * hay que reproducir la consulta con `EXPLAIN` a mano.
 *
 * Todo se apaga con valor 0 (ver config/ops.php). Es de bajo coste: un temporizador ya existente de Laravel y un
 * contador por proceso.
 */
final class QueryMonitor
{
    /** Evita que una petición con un bucle de consultas lentas llene el log. */
    private const MAX_SLOW_LOGS_PER_UNIT = 20;
    private int $queries = 0;

    private int $slowLogged = 0;

    private float $totalMs = 0.0;

    public static function fromConfig() : self
    {
        return new self(
            (float) config('ops.slow_query_ms', 0),
            (int) config('ops.max_queries_per_unit', 0),
            (string) config('ops.lazy_loading', 'off'),
        );
    }

    public function __construct(
        private readonly float $slowMs,
        private readonly int $maxQueries,
        private readonly string $lazyLoading,
    ) {
    }

    /** Cierra una unidad de trabajo (petición HTTP): avisa si hizo demasiadas consultas y reinicia los contadores. */
    public function flush(string $origin) : void
    {
        if ($this->maxQueries > 0 && $this->queries > $this->maxQueries) {
            Log::warning('[db] Demasiadas consultas en una unidad de trabajo', [
                'origin' => $origin,
                'queries' => $this->queries,
                'total_ms' => round($this->totalMs, 1),
                'limit' => $this->maxQueries,
            ]);
        }

        $this->reset();
    }

    public function register() : void
    {
        if ($this->slowMs > 0 || $this->maxQueries > 0) {
            DB::listen($this->onQuery(...));
        }

        if ($this->lazyLoading === 'log') {
            Model::preventLazyLoading();
            Model::handleLazyLoadingViolationUsing(function(Model $model, string $relation) : void {
                Log::warning('[db] Carga perezosa (posible N+1)', [
                    'model' => $model::class,
                    'relation' => $relation,
                    'origin' => $this->origin(),
                ]);
            });
        }
    }

    /** Descarta lo contado sin avisar (jobs y comandos: pueden hacer muchas consultas de forma legítima, p. ej. un sorteo). */
    public function reset() : void
    {
        $this->queries = 0;
        $this->totalMs = 0.0;
        $this->slowLogged = 0;
    }

    private function onQuery(QueryExecuted $query) : void
    {
        $this->queries++;
        $this->totalMs += $query->time;

        if ($this->slowMs > 0 && $query->time >= $this->slowMs && $this->slowLogged < self::MAX_SLOW_LOGS_PER_UNIT) {
            $this->slowLogged++;
            /** @var Connection $connection */
            $connection = $query->connection;
            Log::warning('[db] Consulta lenta', [
                'ms' => round($query->time, 1),
                'connection' => $connection->getName(),
                'sql' => $this->truncate($query->sql),
                'origin' => $this->origin(),
            ]);
        }
    }

    private function origin() : string
    {
        if (app()->runningInConsole()) {
            return 'cli:' . ($_SERVER['argv'][1] ?? 'artisan');
        }

        $request = request();

        return $request->method() . ' ' . ($request->route()?->uri() ?? $request->path());
    }

    private function truncate(string $sql) : string
    {
        return mb_strlen($sql) > 1000 ? mb_substr($sql, 0, 1000) . '…' : $sql;
    }
}
