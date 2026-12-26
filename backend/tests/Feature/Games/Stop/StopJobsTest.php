<?php

namespace Tests\Feature\Games\Stop;

use App\Domains\Games\Stop\Services\StopGameRunner;
use App\Jobs\Games\Stop\AdvanceStopGame;
use App\Jobs\Games\Stop\CloseStopRound;
use App\Jobs\Games\Stop\PublishStopLobbyRoom;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/** Resiliencia de los jobs de Stop: reintentan ante fallos reales y no ante "aún no toca". */
class StopJobsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_unexpected_failure_is_rethrown_so_the_queue_retries_it() : void
    {
        // Ids que no existen: el dominio falla con una excepción que no es de reglas de Stop.
        $runner = app(StopGameRunner::class);

        foreach ([fn () => (new CloseStopRound('999999'))->handle($runner), fn () => (new AdvanceStopGame('999999', 1))->handle($runner)] as $run) {
            try {
                $run();
                $this->fail('El job debía lanzar para que la cola lo reintente.');
            } catch (ModelNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function retries_are_spaced_and_the_final_failure_is_logged_as_critical() : void
    {
        foreach ([new CloseStopRound('7'), new AdvanceStopGame('8', 2)] as $job) {
            $this->assertSame([1, 3], $job->backoff());
            $this->assertSame(3, $job->tries);
        }

        Log::spy();
        (new CloseStopRound('7'))->failed(new RuntimeException('boom'));
        (new AdvanceStopGame('8', 2))->failed(new RuntimeException('boom'));
        Log::shouldHaveReceived('critical')->twice();
    }

    #[Test]
    public function the_dedicated_stop_queue_is_the_default() : void
    {
        // Sin tocar la configuración: el cierre y el avance de rondas no comparten cola con el resto de jobs.
        $this->assertSame('stop', config('stop.queue'));
        $this->assertSame('stop', (new CloseStopRound('1'))->queue);
        $this->assertSame('stop', (new AdvanceStopGame('1', 1))->queue);
        $this->assertSame('stop', (new PublishStopLobbyRoom('1'))->queue);
    }

    #[Test]
    public function the_jobs_use_the_dedicated_queue_only_when_configured() : void
    {
        config(['stop.queue' => null]);
        $this->assertNull((new CloseStopRound('1'))->queue);

        config(['stop.queue' => 'stop']);
        $this->assertSame('stop', (new CloseStopRound('1'))->queue);
        $this->assertSame('stop', (new AdvanceStopGame('1', 1))->queue);
    }
}
