<?php

namespace Tests\Feature\Games\Trivia;

use App\Domains\Games\Trivia\Exceptions\Room\TriviaRoomException;
use App\Domains\Games\Trivia\Models\TriviaRoom;
use App\Domains\Games\Trivia\Services\RoomService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Fase 2 de Trivia Battle: el ruleset es independiente del modo de juego,
 * Classic queda como valor por defecto y Battle solo existe cuando está
 * activado y sin dinero de por medio (cuota, premio o sponsor).
 */
class TriviaRulesetTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['mysql', 'pgsql_trivia'];

    public static function moneyConfigs() : array
    {
        return [
            'cuota de entrada' => [['entry_fee' => 5]],
            'cuota por moneda' => [['fee_by_currency' => ['1' => 2.5]]],
            'premio' => [['prize_amount' => 10]],
            'sponsor' => [['sponsor_prize' => 3]],
            'reparto de premios' => [['prize_payouts' => [['rank' => 1, 'percent' => 1]]]],
        ];
    }

    protected function setUp() : void
    {
        parent::setUp();
        Redis::flushall();
    }

    #[Test]
    #[DataProvider('moneyConfigs')]
    public function a_battle_room_cannot_be_given_money_afterwards(array $money) : void
    {
        config(['trivia.battle.enabled' => true]);
        $id = $this->service()->createRoom($this->config(['ruleset' => 'battle']))->roomId;

        $this->expectException(TriviaRoomException::class);
        $this->service()->updateRoomConfig($id, $money);
    }

    #[Test]
    public function a_free_battle_room_is_created_when_the_feature_is_on() : void
    {
        config(['trivia.battle.enabled' => true]);

        $room = TriviaRoom::findOrFail($this->service()->createRoom($this->config(['ruleset' => 'battle']))->roomId);

        $this->assertSame('battle', $room->ruleset);
        $this->assertTrue($room->isBattle());
    }

    #[Test]
    public function a_free_classic_room_can_be_switched_to_battle_when_enabled() : void
    {
        config(['trivia.battle.enabled' => true]);
        $id = $this->service()->createRoom($this->config())->roomId;

        $this->service()->updateRoomConfig($id, ['ruleset' => 'battle']);

        $this->assertTrue(TriviaRoom::findOrFail($id)->isBattle());
    }

    #[Test]
    public function a_paid_classic_room_cannot_be_switched_to_battle() : void
    {
        config(['trivia.battle.enabled' => true]);
        $id = $this->service()->createRoom($this->config(['entry_fee' => 5]))->roomId;

        $this->expectException(TriviaRoomException::class);
        $this->service()->updateRoomConfig($id, ['ruleset' => 'battle']);

        $this->assertSame('classic', TriviaRoom::findOrFail($id)->ruleset);
    }

    #[Test]
    public function battle_rooms_cannot_be_created_while_the_feature_is_off() : void
    {
        config(['trivia.battle.enabled' => false]);

        $this->expectException(TriviaRoomException::class);
        $this->service()->createRoom($this->config(['ruleset' => 'battle']));
    }

    #[Test]
    #[DataProvider('moneyConfigs')]
    public function battle_rooms_reject_any_money(array $money) : void
    {
        config(['trivia.battle.enabled' => true]);

        $this->expectException(TriviaRoomException::class);
        $this->service()->createRoom($this->config(['ruleset' => 'battle'] + $money));
    }

    #[Test]
    public function classic_rooms_keep_their_fees_and_prizes() : void
    {
        $room = TriviaRoom::findOrFail($this->service()->createRoom($this->config(['entry_fee' => 5, 'prize_amount' => 10]))->roomId);

        $this->assertSame('classic', $room->ruleset);
        $this->assertEquals(5, $room->entry_fee);
    }

    #[Test]
    public function rooms_default_to_classic_rules() : void
    {
        $room = TriviaRoom::findOrFail($this->service()->createRoom($this->config())->roomId);

        $this->assertSame('classic', $room->ruleset);
        $this->assertFalse($room->isBattle());
    }

    #[Test]
    public function unknown_rulesets_fall_back_to_classic() : void
    {
        $room = TriviaRoom::findOrFail($this->service()->createRoom($this->config(['ruleset' => 'cualquiera']))->roomId);

        $this->assertSame('classic', $room->ruleset);
    }

    private function config(array $overrides = []) : array
    {
        return array_merge([
            'host_id' => '900000000000000001',
            'title' => 'Sala de prueba',
            'max_players' => 10,
            'question_count' => 5,
            'time_per_question' => 15,
        ], $overrides);
    }

    private function service() : RoomService
    {
        return app(RoomService::class);
    }
}
