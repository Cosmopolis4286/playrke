<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Índices candidatos a sobrar: sin uso desde el último arranque del servidor, o redundantes (otro índice los cubre).
 *
 * Es solo un informe. Un índice «sin uso» puede serlo porque el servidor se reinició hace poco o porque solo lo usa un
 * proceso mensual: revisa con un servidor que lleve al menos 30 días arriba antes de borrar nada (criterio en docs/operations/BASE_DE_DATOS.md), y nunca borres uno que sea
 * clave única (garantiza datos, no velocidad).
 */
final class DbIndexReportCommand extends Command
{
    protected $description = 'Informe de índices sin uso o redundantes (solo lectura)';

    protected $signature = 'db:index-report {--connection= : Conexión (por defecto la principal: mysql; pgsql_trivia para Trivia/Stop)}';

    public function handle() : int
    {
        $name = $this->option('connection') ?: config('database.default');

        try {
            $connection = DB::connection($name);
            $driver = $connection->getDriverName();

            return match ($driver) {
                'mysql', 'mariadb' => $this->mysql($connection),
                'pgsql' => $this->postgres($connection),
                default => $this->failWith("Driver no soportado: {$driver}"),
            };
        } catch (Throwable $e) {
            return $this->failWith('No se pudo leer el estado de los índices: ' . $e->getMessage());
        }
    }

    private function failWith(string $message) : int
    {
        $this->error($message);

        return self::FAILURE;
    }

    private function mysql(\Illuminate\Database\Connection $db) : int
    {
        if (! (bool) $db->selectOne('SELECT @@performance_schema AS on_')->on_) {
            return $this->failWith('performance_schema está apagado: MySQL no registra el uso de índices. Actívalo (--performance-schema=ON) y vuelve a ejecutar tras unos días de tráfico.');
        }

        $uptimeDays = round(((int) $db->selectOne("SHOW GLOBAL STATUS LIKE 'Uptime'")->Value) / 86400, 1);
        $schema = $db->getDatabaseName();

        $unused = $db->select('SELECT object_name AS tabla, index_name AS indice FROM sys.schema_unused_indexes WHERE object_schema = ? ORDER BY object_name, index_name', [$schema]);
        $redundant = $db->select('SELECT table_name AS tabla, redundant_index_name AS indice, dominant_index_name AS cubierto_por FROM sys.schema_redundant_indexes WHERE table_schema = ? ORDER BY table_name', [$schema]);

        $this->info("Servidor en marcha hace {$uptimeDays} días" . ($uptimeDays < 30 ? ' (poco: espera a tener al menos 30 días antes de decidir; ver docs/operations/BASE_DE_DATOS.md).' : '.'));
        $this->section('Índices sin uso', $unused, ['tabla', 'indice']);
        $this->section('Índices redundantes', $redundant, ['tabla', 'indice', 'cubierto_por']);

        return self::SUCCESS;
    }

    private function postgres(\Illuminate\Database\Connection $db) : int
    {
        $stats = $db->selectOne('SELECT stats_reset FROM pg_stat_database WHERE datname = current_database()');
        $this->info('Estadísticas reiniciadas por última vez: ' . ($stats->stats_reset ?? 'nunca'));

        $unused = $db->select('SELECT s.relname AS tabla, s.indexrelname AS indice, pg_size_pretty(pg_relation_size(s.indexrelid)) AS tamano
            FROM pg_stat_user_indexes s
            JOIN pg_index i ON i.indexrelid = s.indexrelid
            WHERE s.idx_scan = 0 AND NOT i.indisunique AND NOT i.indisprimary
            ORDER BY pg_relation_size(s.indexrelid) DESC');
        $this->section('Índices sin uso (no únicos)', $unused, ['tabla', 'indice', 'tamano']);

        return self::SUCCESS;
    }

    /** @param array<int, object> $rows */
    private function section(string $title, array $rows, array $columns) : void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}: " . count($rows) . '</>');
        if ($rows !== []) {
            $this->table($columns, array_map(fn ($row) => array_map(fn ($c) => $row->{$c}, $columns), $rows));
        }
    }
}
