<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Events\BingoCardSold;
use App\Domains\Games\Bingo\Events\BingoGameEnded;
use App\Domains\Games\Bingo\Events\BingoLobbyRoomChanged;
use App\Domains\Games\Bingo\Events\BingoNumberCalled;
use App\Domains\Games\Bingo\Events\BingoPlayerRoomCardsUpdated;
use App\Domains\Games\Bingo\Events\BingoReaction;
use App\Domains\Games\Bingo\Events\BingoRoomUpdated;
use App\Domains\Games\Bingo\Events\RoomTimeSync;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/** Los avisos de apoyo van por la cola `bingo-events`; los del sorteo siguen saliendo en el acto. */
class BingoQueuedBroadcastsTest extends TestCase
{
    /** @return array<string, array{0: class-string}> */
    public static function supportEvents() : array
    {
        return [
            'sala actualizada' => [BingoRoomUpdated::class],
            'cartones del jugador' => [BingoPlayerRoomCardsUpdated::class],
            'lobby' => [BingoLobbyRoomChanged::class],
            'reloj' => [RoomTimeSync::class],
            'venta' => [BingoCardSold::class],
            'reaccion' => [BingoReaction::class],
        ];
    }

    #[Test]
    #[DataProvider('supportEvents')]
    public function los_avisos_de_apoyo_usan_la_cola_propia(string $class) : void
    {
        $event = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        $this->assertNotInstanceOf(ShouldBroadcastNow::class, $event);
        $this->assertSame('bingo-events', $event->broadcastQueue());
        $this->assertFalse($event->shouldBroadcastNow());
        $this->assertSame(3, $event->tries);

        config(['bingo.broadcast.queued' => false, 'bingo.broadcast.queue' => 'otra']);
        $this->assertTrue($event->shouldBroadcastNow());
        $this->assertSame('otra', $event->broadcastQueue());
    }

    #[Test]
    public function los_avisos_del_sorteo_siguen_siendo_inmediatos() : void
    {
        foreach ([BingoNumberCalled::class, BingoGameEnded::class] as $class) {
            $this->assertInstanceOf(ShouldBroadcastNow::class, (new ReflectionClass($class))->newInstanceWithoutConstructor());
        }
    }
}
