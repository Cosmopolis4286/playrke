<?php

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Events\BingoReaction;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Game\BingoReactionService;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Reacciones de sala: lista cerrada, enfriamiento por jugador y payload anónimo. */
class BingoReactionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp() : void
    {
        parent::setUp();
        config(['broadcasting.default' => 'null']);
        Cache::flush();
        GameStatus::forgetCache();
        foreach (['IN_PROGRESS', 'FINISHED'] as $code) {
            GameStatus::firstOrCreate(['code' => $code], ['label' => $code]);
        }
    }

    #[Test]
    public function acepta_un_emoji_permitido_y_aplica_enfriamiento_por_jugador() : void
    {
        $room = $this->room('IN_PROGRESS');
        $service = app(BingoReactionService::class);

        $service->react($room, 'user:1', '🎉');
        $this->expectException(DomainException::class);
        $service->react($room, 'user:1', '🎉');
    }

    #[Test]
    public function otro_jugador_no_comparte_el_enfriamiento() : void
    {
        $room = $this->room('IN_PROGRESS');
        $service = app(BingoReactionService::class);

        $service->react($room, 'user:1', '🎉');
        $service->react($room, 'user:2', '🔥');

        $this->assertTrue(true);
    }

    #[Test]
    public function rechaza_emojis_fuera_de_la_lista_y_salas_terminadas() : void
    {
        $service = app(BingoReactionService::class);

        try {
            $service->react($this->room('IN_PROGRESS'), 'user:1', '💩');
            $this->fail('Debió rechazar el emoji');
        } catch (DomainException) {
            $this->assertTrue(true);
        }

        $this->expectException(DomainException::class);
        $service->react($this->room('FINISHED'), 'user:9', '🎉');
    }

    #[Test]
    public function el_payload_no_lleva_identidad_del_jugador() : void
    {
        $event = new BingoReaction(7, '🍀');

        $this->assertSame(['room_id' => 7, 'emoji' => '🍀'], $event->broadcastWith());
        $this->assertSame('Reaction', $event->broadcastAs());
    }

    private function room(string $status) : BingoRoom
    {
        return BingoRoom::create([
            'uuid_code' => (string) Str::uuid(),
            'status_id' => GameStatus::codeToId($status),
            'creator_user_id' => User::factory()->create()->id,
            'prize_pool' => 0,
        ])->fresh();
    }
}
