<?php

declare(strict_types=1);

namespace Tests\Unit\Domains\Bingo;

use App\Domains\Games\Bingo\Events\BingoRoomUpdated;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * El listado de salas se suscribe con el ID hasheado y la página de juego con el numérico:
 * el evento debe salir por ambos canales para que ninguna se quede sin actualizaciones en vivo.
 */
class BingoRoomUpdatedChannelsTest extends TestCase
{
    #[Test]
    public function it_broadcasts_on_the_hashed_and_the_numeric_room_channel() : void
    {
        $event = new BingoRoomUpdated('AbC12', 150.0, 7, 2.5, numericRoomId: '4242');

        $this->assertSame(['bingo.room.AbC12', 'bingo.room.4242'], array_map(fn ($c) => $c->name, $event->broadcastOn()));
        $this->assertSame('AbC12', $event->broadcastWith()['room_id'], 'El payload conserva el ID del listado para que patchRoom() encuentre la sala');
    }

    #[Test]
    public function it_does_not_duplicate_the_channel_when_both_ids_are_equal_or_the_numeric_one_is_missing() : void
    {
        $same = new BingoRoomUpdated('77', 1.0, 1, 1.0, numericRoomId: '77');
        $without = new BingoRoomUpdated('77', 1.0, 1, 1.0);

        $this->assertSame(['bingo.room.77'], array_map(fn ($c) => $c->name, $same->broadcastOn()));
        $this->assertSame(['bingo.room.77'], array_map(fn ($c) => $c->name, $without->broadcastOn()));
    }
}
