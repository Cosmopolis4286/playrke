<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Services\TriviaJoinBroadcaster;
use App\Events\Games\Trivia\TriviaPlayerJoined;
use App\Events\Games\Trivia\TriviaPlayersJoined;
use App\Jobs\Games\Trivia\PublishTriviaRoomJoins;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Las entradas seguidas a la sala de espera se juntan: una al instante y un único aviso final con el resto. */
class TriviaJoinBroadcasterTest extends TestCase
{
    protected function setUp() : void
    {
        parent::setUp();
        Cache::flush();
        Event::fake([TriviaPlayerJoined::class, TriviaPlayersJoined::class]);
        Queue::fake();
        config(['trivia.room.join_coalesce_seconds' => 1]);
    }

    #[Test]
    public function a_burst_is_one_immediate_notice_and_one_final_notice_with_everyone_else() : void
    {
        $broadcaster = app(TriviaJoinBroadcaster::class);

        foreach (range(1, 5) as $n) {
            $broadcaster->announce('room-1', "p{$n}", "Jugador {$n}", $n);
        }

        Event::assertDispatchedTimes(TriviaPlayerJoined::class, 1); // el primero, al instante
        Queue::assertPushed(PublishTriviaRoomJoins::class, 1); // los otros cuatro: un solo aviso final

        $broadcaster->publishPending('room-1');

        Event::assertDispatchedTimes(TriviaPlayersJoined::class, 1);
        Event::assertDispatched(TriviaPlayersJoined::class, fn (TriviaPlayersJoined $e) => array_column($e->players, 'id') === ['p2', 'p3', 'p4', 'p5']
            && $e->overflow === 0 && $e->currentPlayerCount === 5);
    }

    #[Test]
    public function a_final_notice_with_nothing_pending_sends_nothing() : void
    {
        app(TriviaJoinBroadcaster::class)->publishPending('room-5');

        Event::assertNotDispatched(TriviaPlayersJoined::class);
    }

    #[Test]
    public function a_new_burst_after_the_final_notice_is_coalesced_again() : void
    {
        $broadcaster = app(TriviaJoinBroadcaster::class);
        $broadcaster->announce('room-2', 'a', 'A', 1);
        $broadcaster->announce('room-2', 'b', 'B', 2);
        $broadcaster->publishPending('room-2');

        $broadcaster->announce('room-2', 'c', 'C', 3); // dentro de la ventana que reabre el aviso final

        Event::assertDispatchedTimes(TriviaPlayerJoined::class, 1);
        Queue::assertPushed(PublishTriviaRoomJoins::class, 2);
    }

    #[Test]
    public function more_players_than_fit_in_one_notice_report_the_overflow() : void
    {
        $broadcaster = app(TriviaJoinBroadcaster::class);
        $broadcaster->announce('room-3', 'first', 'Primero', 1);
        foreach (range(1, TriviaPlayersJoined::MAX_PLAYERS + 20) as $n) {
            $broadcaster->announce('room-3', "p{$n}", "J{$n}", $n + 1);
        }

        $broadcaster->publishPending('room-3');

        Event::assertDispatched(TriviaPlayersJoined::class, fn (TriviaPlayersJoined $e) => count($e->players) === TriviaPlayersJoined::MAX_PLAYERS && $e->overflow === 20);
    }

    #[Test]
    public function with_the_window_at_zero_every_join_is_announced() : void
    {
        config(['trivia.room.join_coalesce_seconds' => 0]);
        $broadcaster = app(TriviaJoinBroadcaster::class);

        foreach (range(1, 3) as $n) {
            $broadcaster->announce('room-4', "p{$n}", "J{$n}", $n);
        }

        Event::assertDispatchedTimes(TriviaPlayerJoined::class, 3);
        Queue::assertNotPushed(PublishTriviaRoomJoins::class);
    }
}
