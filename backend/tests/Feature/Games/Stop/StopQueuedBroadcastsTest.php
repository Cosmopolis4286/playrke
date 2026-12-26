<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Stop;

use App\Events\Games\Stop\StopGameFinished;
use App\Events\Games\Stop\StopLobbyChanged;
use App\Events\Games\Stop\StopPlayersChanged;
use App\Events\Games\Stop\StopRematchReady;
use App\Events\Games\Stop\StopRoundClosed;
use App\Events\Games\Stop\StopRoundStarted;
use App\Events\Games\Stop\StopStopPressed;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Los avisos en vivo de Stop salen por una cola propia, reintentan y se pueden volver síncronos por configuración. */
class StopQueuedBroadcastsTest extends TestCase
{
    /** @return array<string, array{0: object}> */
    public static function events() : array
    {
        return [
            'ronda empezada' => [new StopRoundStarted('g1', ['round' => ['id' => 'r1']])],
            'stop pulsado' => [new StopStopPressed('g1', ['round_id' => 'r1'])],
            'ronda cerrada' => [new StopRoundClosed('g1', ['round_id' => 'r1', 'number' => 1])],
            'partida terminada' => [new StopGameFinished('g1', ['status' => 'finished'])],
            'jugadores' => [new StopPlayersChanged('g1', ['players' => []])],
            'revancha' => [new StopRematchReady('g1', ['rematch_game_id' => 'g2'])],
            'lobby' => [new StopLobbyChanged('remove', 'g1')],
        ];
    }

    #[Test]
    public function broadcasting_pushes_a_job_to_the_stop_events_queue_with_the_retry_settings() : void
    {
        Queue::fake();

        broadcast(new StopStopPressed('g1', ['round_id' => 'r1']));

        Queue::assertPushedOn('stop-events', BroadcastEvent::class, fn (BroadcastEvent $job) => $job->tries === 3 && $job->backoff === [1, 3] && $job->timeout === 15);
    }

    #[Test]
    #[DataProvider('events')]
    public function each_event_is_queued_with_retries_on_its_own_queue(object $event) : void
    {
        $this->assertInstanceOf(ShouldBroadcast::class, $event);
        $this->assertNotInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertFalse($event->shouldBroadcastNow());
        $this->assertSame('stop-events', $event->broadcastQueue());
        $this->assertSame(3, $event->tries);
        $this->assertSame([1, 3], $event->backoff);
    }

    #[Test]
    public function the_clock_sample_is_taken_when_publishing_not_when_the_event_was_created() : void
    {
        $game = new StopRoundStarted('g1', ['round' => []]);
        $lobby = new StopLobbyChanged('remove', 'g1');
        usleep(30_000);

        $this->assertGreaterThanOrEqual($game->serverTimestampMs + 25, $game->broadcastWith()['server_timestamp']);
        $this->assertGreaterThanOrEqual($lobby->serverTimestampMs + 25, $lobby->broadcastWith()['server_timestamp']);
    }

    #[Test]
    #[DataProvider('events')]
    public function the_flag_turns_them_back_into_synchronous_broadcasts(object $event) : void
    {
        config(['stop.broadcast.queued' => false]);

        $this->assertTrue($event->shouldBroadcastNow());
    }

    #[Test]
    public function the_queue_name_comes_from_config() : void
    {
        config(['stop.broadcast.queue' => 'otra']);

        $this->assertSame('otra', (new StopRoundClosed('g1', []))->broadcastQueue());
    }

    #[Test]
    public function with_the_flag_off_nothing_is_queued() : void
    {
        Queue::fake();
        config(['stop.broadcast.queued' => false, 'broadcasting.default' => 'null']);

        broadcast(new StopStopPressed('g1', ['round_id' => 'r1']));

        Queue::assertNothingPushed();
    }
}
