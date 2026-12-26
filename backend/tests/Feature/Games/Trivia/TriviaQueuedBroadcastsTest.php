<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Events\Games\Trivia\TriviaGameCancelled;
use App\Events\Games\Trivia\TriviaGameFinished;
use App\Events\Games\Trivia\TriviaGamePaused;
use App\Events\Games\Trivia\TriviaGameResumed;
use App\Events\Games\Trivia\TriviaGameStarted;
use App\Events\Games\Trivia\TriviaQuestionClosed;
use App\Events\Games\Trivia\TriviaQuestionSent;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Los avisos del ciclo de la partida salen por una cola propia, reintentan y se pueden volver síncronos por configuración. */
class TriviaQueuedBroadcastsTest extends TestCase
{
    /** @return array<string, array{0: object}> */
    public static function events() : array
    {
        return [
            'pregunta enviada' => [new TriviaQuestionSent('r1', 'g1', 0, 5, ['id' => 'q1'])],
            'pregunta cerrada' => [new TriviaQuestionClosed('r1', 'g1', 'q1', 0, 5, 1, [1, 0], 1, 2, 4, 'timeout')],
            'partida terminada' => [new TriviaGameFinished('r1', 'g1', [])],
            'partida iniciada' => [new TriviaGameStarted('r1', 'ABC123', 'g1', 10, 15)],
            'pausa' => [new TriviaGamePaused('r1', 'g1', 'host')],
            'reanudada' => [new TriviaGameResumed('r1', 'g1', 10, 123_000)],
            'cancelada' => [new TriviaGameCancelled('r1', 'g1', 'x')],
        ];
    }

    public function test_broadcasting_pushes_a_job_to_the_trivia_events_queue_with_the_event_retry_settings() : void
    {
        Queue::fake();

        broadcast(new TriviaGameFinished('r1', 'g1', []));

        Queue::assertPushedOn('trivia-events', BroadcastEvent::class, fn (BroadcastEvent $job) => $job->tries === 3 && $job->backoff === [1, 3] && $job->timeout === 15);
    }

    #[DataProvider('events')]
    public function test_each_cycle_event_is_queued_with_retries_on_its_own_queue(object $event) : void
    {
        $this->assertInstanceOf(ShouldBroadcast::class, $event);
        $this->assertNotInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertFalse($event->shouldBroadcastNow());
        $this->assertSame('trivia-events', $event->broadcastQueue());
        $this->assertSame(3, $event->tries);
        $this->assertSame([1, 3], $event->backoff);
    }

    public function test_the_clock_sample_is_taken_when_publishing_not_when_the_event_was_created() : void
    {
        $event = new TriviaQuestionSent('r1', 'g1', 0, 5, ['id' => 'q1']);
        usleep(30_000);

        $sample = $event->broadcastWith()['server_timestamp'];

        $this->assertGreaterThanOrEqual($event->serverTimestamp + 25, $sample);
    }

    #[DataProvider('events')]
    public function test_the_flag_turns_them_back_into_synchronous_broadcasts(object $event) : void
    {
        config(['trivia.broadcast.queued' => false]);

        $this->assertTrue($event->shouldBroadcastNow());
    }

    public function test_the_queue_name_comes_from_config() : void
    {
        config(['trivia.broadcast.queue' => 'otra']);

        $this->assertSame('otra', (new TriviaGameFinished('r1', 'g1', []))->broadcastQueue());
    }

    public function test_with_the_flag_off_nothing_is_queued() : void
    {
        Queue::fake();
        config(['trivia.broadcast.queued' => false, 'broadcasting.default' => 'null']);

        broadcast(new TriviaGameFinished('r1', 'g1', []));

        Queue::assertNothingPushed();
    }
}
