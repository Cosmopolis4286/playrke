<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Providers\AppServiceProvider;
use App\Support\Ops\Heartbeat;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\File;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Healthchecks de Docker de workers y scheduler: un proceso vivo pero sin trabajar se marca no saludable. */
class OpsHealthCommandTest extends TestCase
{
    protected function setUp() : void
    {
        parent::setUp();
        File::deleteDirectory(storage_path('framework/health'));
    }

    protected function tearDown() : void
    {
        File::deleteDirectory(storage_path('framework/health'));
        parent::tearDown();
    }

    #[Test]
    public function a_busy_worker_is_healthy_until_its_job_exceeds_the_limit() : void
    {
        // Durante un trabajo largo (p. ej. un sorteo) no hay latidos de ciclo: cuenta el tiempo del trabajo.
        Heartbeat::workerBusy(time() - 500);
        $this->artisan('ops:health', ['target' => 'worker', '--max-busy' => 900])->assertExitCode(0);

        Heartbeat::workerBusy(time() - 1000);
        $this->artisan('ops:health', ['target' => 'worker', '--max-busy' => 900])->assertExitCode(1);
    }

    #[Test]
    public function a_worker_without_any_heartbeat_is_unhealthy() : void
    {
        $this->artisan('ops:health', ['target' => 'worker'])->assertExitCode(1);
    }

    #[Test]
    public function an_idle_worker_is_healthy_only_while_its_heartbeat_is_recent() : void
    {
        Heartbeat::workerIdle(time() - 30);
        $this->artisan('ops:health', ['target' => 'worker'])->assertExitCode(0);

        Heartbeat::workerIdle(time() - 300);
        $this->artisan('ops:health', ['target' => 'worker'])->assertExitCode(1);
    }

    #[Test]
    public function queue_worker_events_write_the_heartbeat_only_when_enabled() : void
    {
        // Desactivado (local y tests): no escribe nada.
        event(new Looping('redis', 'default'));
        $this->assertNull(Heartbeat::worker());

        config(['ops.worker_health' => true]);
        $this->app->getProvider(AppServiceProvider::class)->boot();

        event(new Looping('redis', 'default'));
        $this->assertNotNull(Heartbeat::worker());
        $this->assertNull(Heartbeat::worker()['busy_since']);

        $job = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->shouldReceive('payload')->andReturn([]);
        event(new JobProcessing('redis', $job));
        $this->assertNotNull(Heartbeat::worker()['busy_since']);

        event(new JobProcessed('redis', $job));
        $this->assertNull(Heartbeat::worker()['busy_since']);
    }

    #[Test]
    public function the_scheduler_is_healthy_only_while_its_minute_heartbeat_is_recent() : void
    {
        $this->artisan('ops:health', ['target' => 'scheduler'])->assertExitCode(1);

        $this->artisan('ops:scheduler-heartbeat')->assertExitCode(0);
        $this->artisan('ops:health', ['target' => 'scheduler'])->assertExitCode(0);

        Heartbeat::schedulerBeat(time() - 600);
        $this->artisan('ops:health', ['target' => 'scheduler', '--max-age' => 180])->assertExitCode(1);
    }
}
