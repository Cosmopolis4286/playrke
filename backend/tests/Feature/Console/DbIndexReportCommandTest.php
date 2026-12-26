<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DbIndexReportCommandTest extends TestCase
{
    #[Test]
    public function an_unknown_connection_fails_cleanly() : void
    {
        $this->artisan('db:index-report', ['--connection' => 'no_existe'])->assertFailed();
    }

    #[Test]
    public function it_explains_when_mysql_has_no_index_usage_stats_instead_of_crashing() : void
    {
        $perfSchema = (bool) DB::selectOne('SELECT @@performance_schema AS p')->p;

        $result = $this->artisan('db:index-report');
        $perfSchema ? $result->expectsOutputToContain('Índices redundantes')->assertSuccessful()
                    : $result->expectsOutputToContain('performance_schema está apagado')->assertFailed();
    }

    #[Test]
    public function it_reports_on_postgres_without_failing() : void
    {
        $this->artisan('db:index-report', ['--connection' => 'pgsql_trivia'])
            ->expectsOutputToContain('Índices sin uso')
            ->assertSuccessful();
    }
}
