<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Ops\QueryMonitor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class QueryMonitorTest extends TestCase
{
    #[Test]
    public function a_slow_query_is_logged_with_its_sql_but_never_its_bindings() : void
    {
        Log::spy();
        (new QueryMonitor(slowMs: 20, maxQueries: 0, lazyLoading: 'off'))->register();

        DB::select('SELECT SLEEP(0.05), ? AS secreto', ['correo-privado@example.com']);

        Log::shouldHaveReceived('warning')->withArgs(function(string $message, array $context) {
            return str_contains($message, 'Consulta lenta')
                && str_contains($context['sql'], 'SLEEP')
                && ! str_contains(json_encode($context), 'correo-privado')
                && $context['ms'] >= 20;
        })->once();
    }

    #[Test]
    public function fast_queries_are_not_logged_and_zero_disables_the_monitor() : void
    {
        Log::spy();
        (new QueryMonitor(slowMs: 0, maxQueries: 0, lazyLoading: 'off'))->register();

        DB::select('SELECT SLEEP(0.03)');

        Log::shouldNotHaveReceived('warning');
    }

    #[Test]
    public function reset_discards_the_count_without_warning() : void
    {
        Log::spy();
        $monitor = new QueryMonitor(slowMs: 0, maxQueries: 2, lazyLoading: 'off');
        $monitor->register();

        foreach (range(1, 5) as $i) {
            DB::select('SELECT 1');
        }
        $monitor->reset();
        $monitor->flush('cli');

        Log::shouldNotHaveReceived('warning');
    }

    #[Test]
    public function too_many_queries_in_one_unit_of_work_warn_once_and_the_counter_resets() : void
    {
        Log::spy();
        $monitor = new QueryMonitor(slowMs: 0, maxQueries: 3, lazyLoading: 'off');
        $monitor->register();

        foreach (range(1, 5) as $i) {
            DB::select('SELECT 1');
        }
        $monitor->flush('GET api/demo');
        $monitor->flush('GET api/demo');

        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c) => str_contains($m, 'Demasiadas') && $c['queries'] === 5 && $c['origin'] === 'GET api/demo')->once();
    }
}
