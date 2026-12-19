<?php

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPayment\BingoCardPayment;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Pattern\BingoPattern;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Services\Game\BingoDrawService;
use App\Domains\Games\Bingo\ValueObjects\BingoVariant;
use App\Models\Currency;
use App\Models\Game;
use App\Models\Games\Common\Jackpot\JackpotType;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\Jackpot;
use App\Models\JackpotMovement;
use App\Models\User;
use App\Services\Jackpot\JackpotLedgerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Entrega del jackpot progresivo: el cartón lleno (FULL HOUSE) en pocas bolas
 * se lleva el pozo, sumado al premio de la ronda y con descuento idempotente.
 */
class BingoJackpotAwardTest extends TestCase
{
    use DatabaseTransactions;

    private string $currencyId;
    private string $previousSqlMode = '';

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $this->previousSqlMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        DB::statement("SET SESSION sql_mode = ''");
        Cache::flush();
        GameStatus::forgetCache();

        foreach (['ACTIVE', 'IN_PROGRESS', 'FINISHED'] as $code) {
            GameStatus::firstOrCreate(['code' => $code], ['label' => $code]);
        }

        $this->currencyId = (string) Currency::firstOrCreate(
            ['iso_code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'type' => 'FIAT', 'decimal_places' => 2, 'status' => 'ACTIVE'],
        )->id;
    }

    protected function tearDown() : void
    {
        DB::statement('SET SESSION sql_mode = ?', [$this->previousSqlMode]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    #[Test]
    public function el_ledger_entrega_el_pozo_una_sola_vez_por_clave() : void
    {
        $type = $this->makeJackpotType(awardMaxBalls: 40, pot: 100);
        $ledger = app(JackpotLedgerService::class);

        $first = $ledger->award((string) $type->id, 'k:round:card1', 'k:round');
        $again = $ledger->award((string) $type->id, 'k:round:card1', 'k:round');

        $this->assertEqualsWithDelta(100.0, $first, 0.001);
        $this->assertSame(0.0, $again);
        $this->assertEqualsWithDelta(0.0, (float) Jackpot::where('jackpot_type_id', $type->id)->value('amount'), 0.001);
        $this->assertSame(1, JackpotMovement::where('type', JackpotMovement::TYPE_AWARD)->count());
    }

    #[Test]
    public function ganadores_compartidos_reparten_el_mismo_pozo_sin_pasarse() : void
    {
        $type = $this->makeJackpotType(awardMaxBalls: 40, pot: 100.01);
        $ledger = app(JackpotLedgerService::class);

        $a = $ledger->award((string) $type->id, 'r:round:a', 'r:round', shareCount: 3);
        $b = $ledger->award((string) $type->id, 'r:round:b', 'r:round', shareCount: 3);
        $c = $ledger->award((string) $type->id, 'r:round:c', 'r:round', shareCount: 3);

        $this->assertEqualsWithDelta(33.33, $a, 0.001);
        $this->assertEqualsWithDelta(33.33, $b, 0.001);
        $this->assertEqualsWithDelta(33.33, $c, 0.001);
        $this->assertLessThanOrEqual(100.01, $a + $b + $c);
        $this->assertGreaterThanOrEqual(0.0, (float) Jackpot::where('jackpot_type_id', $type->id)->value('amount'));
    }

    #[Test]
    public function el_full_house_en_pocas_bolas_suma_el_jackpot_al_premio() : void
    {
        $type = $this->makeJackpotType(awardMaxBalls: 40, pot: 80);
        ['room' => $room, 'round' => $round, 'pattern' => $pattern] = $this->makeRoom('ALL', $type);
        $room->update(['prize_pool' => 100]);
        $card = $this->makeCard($room);
        $this->seedDraws($room, $round, 30);

        $result = app(BingoDrawService::class)->claimCardWin($room->fresh(), $round, $pattern, (string) $card->id, (int) BingoDraw::where('round_id', $round->id)->max('id'));

        $this->assertNotNull($result);
        $prize = BingoCardPrize::where('round_id', $round->id)->firstOrFail();
        // Premio de la ronda (100 % del bote) + pozo entero.
        $this->assertEqualsWithDelta(180.0, (float) $prize->usd_amount, 0.01);
        $this->assertStringContainsString('jackpot', (string) $prize->prize_notes);
        $this->assertEqualsWithDelta(0.0, (float) Jackpot::where('jackpot_type_id', $type->id)->value('amount'), 0.001);
    }

    #[Test]
    public function con_demasiadas_bolas_o_sin_regla_el_pozo_no_se_entrega() : void
    {
        // Demasiadas bolas.
        $type = $this->makeJackpotType(awardMaxBalls: 20, pot: 80);
        ['room' => $room, 'round' => $round, 'pattern' => $pattern] = $this->makeRoom('ALL', $type);
        $room->update(['prize_pool' => 100]);
        $card = $this->makeCard($room);
        $this->seedDraws($room, $round, 30);

        app(BingoDrawService::class)->claimCardWin($room->fresh(), $round, $pattern, (string) $card->id, (int) BingoDraw::where('round_id', $round->id)->max('id'));

        $this->assertEqualsWithDelta(100.0, (float) BingoCardPrize::where('round_id', $round->id)->value('usd_amount'), 0.01);
        $this->assertEqualsWithDelta(80.0, (float) Jackpot::where('jackpot_type_id', $type->id)->value('amount'), 0.001);

        // Sin regla (award_max_balls NULL): solo acumula, como antes.
        $noRule = $this->makeJackpotType(awardMaxBalls: null, pot: 50);
        ['room' => $room2, 'round' => $round2, 'pattern' => $pattern2] = $this->makeRoom('ALL', $noRule);
        $room2->update(['prize_pool' => 100]);
        $card2 = $this->makeCard($room2);
        $this->seedDraws($room2, $round2, 5);

        app(BingoDrawService::class)->claimCardWin($room2->fresh(), $round2, $pattern2, (string) $card2->id, (int) BingoDraw::where('round_id', $round2->id)->max('id'));

        $this->assertEqualsWithDelta(100.0, (float) BingoCardPrize::where('round_id', $round2->id)->value('usd_amount'), 0.01);
        $this->assertEqualsWithDelta(50.0, (float) Jackpot::where('jackpot_type_id', $noRule->id)->value('amount'), 0.001);
    }

    #[Test]
    public function la_migracion_activa_45_bolas_solo_donde_no_hay_regla() : void
    {
        $unset = $this->makeJackpotType(awardMaxBalls: null, pot: 0);
        $custom = $this->makeJackpotType(awardMaxBalls: 30, pot: 0);

        (include database_path('migrations/2026_12_19_000003_set_default_jackpot_award_balls.php'))->up();

        $this->assertSame(45, (int) $unset->fresh()->award_max_balls);
        $this->assertSame(30, (int) $custom->fresh()->award_max_balls, 'No pisa la regla de un admin');
    }

    private function makeJackpotType(?int $awardMaxBalls, float $pot) : JackpotType
    {
        $game = Game::firstOrCreate(['name' => 'Bingo'], ['status' => 'ACTIVE']);

        $type = JackpotType::create([
            'game_id' => (string) $game->id,
            'currency_id' => $this->currencyId,
            'code' => 'T' . Str::upper(Str::random(8)),
            'label' => 'Test',
            'periodicity' => JackpotType::PERIODICITY_PER_ROOM,
            'status' => 'ACTIVE',
            'award_max_balls' => $awardMaxBalls,
        ]);

        Jackpot::create(['jackpot_type_id' => (string) $type->id, 'amount' => $pot]);

        return $type;
    }

    private function seedDraws(BingoRoom $room, BingoRound $round, int $count) : void
    {
        for ($i = 1; $i <= $count; $i++) {
            BingoDraw::create([
                'room_id' => $room->id,
                'round_id' => $round->id,
                'chip' => $i,
                'code' => 'X-' . $i,
                'time' => time(),
                'status' => 'FINISHED',
            ]);
        }
    }

    private function makeCard(BingoRoom $room) : BingoCard
    {
        $user = User::factory()->create();

        $roomUser = BingoRoomUser::create([
            'room_id' => $room->id,
            'user_id' => $user->id,
            'role' => BingoRoomUser::ROLE_PLAYER,
            'cards_purchased' => 1,
            'winner' => 'N',
        ]);

        $lot = BingoCardLot::create([
            'room_id' => $room->id,
            'user_id' => $user->id,
            'room_user_id' => $roomUser->id,
            'currency_id' => $this->currencyId,
            'card_count' => 1,
            'card_price' => 1,
            'exchange_rate' => 1,
            'sale_amount' => 1,
        ]);

        BingoCardPayment::create([
            'payment_method' => 'BANK_TRANSFER',
            'room_id' => $room->id,
            'seller_user_id' => $room->creator_user_id,
            'user_id' => $user->id,
            'currency_id' => $this->currencyId,
            'card_lot_id' => $lot->id,
            'payment_amount' => 1,
            'payment_status' => 'APPROVED',
        ]);

        return BingoCard::create([
            'room_id' => $room->id,
            'creator_user_id' => $user->id,
            'room_user_id' => $roomUser->id,
            'card_lot_id' => $lot->id,
            'currency_id' => $this->currencyId,
            'serial_number' => 'SN-' . Str::random(10),
            'card_numbers' => [
                'B' => [1, 2, 3, 4, 5],
                'I' => [16, 17, 18, 19, 20],
                'N' => [31, 32, null, 34, 35],
                'G' => [46, 47, 48, 49, 50],
                'O' => [61, 62, 63, 64, 65],
            ],
            'card_hash' => hash('sha256', Str::random(20)),
            'status' => BingoCard::STATUS_ACTIVE,
        ]);
    }

    /** @return array{room: BingoRoom, round: BingoRound, pattern: BingoPattern} */
    private function makeRoom(string $boxes, JackpotType $type) : array
    {
        $creator = User::factory()->create();

        $room = BingoRoom::create([
            'uuid_code' => (string) Str::uuid(),
            'status_id' => GameStatus::codeToId('IN_PROGRESS'),
            'creator_user_id' => $creator->id,
            'prize_pool' => 0,
        ]);

        $config = BingoRoomConfig::create([
            'room_id' => $room->id,
            'room_type_id' => '960000000000000001',
            'creator_user_id' => $creator->id,
            'connection_type_id' => '960000000000000002',
            'prize_pool_type_id' => '960000000000000003',
            'game_variant' => BingoVariant::BINGO_75,
            'rounds' => '1',
            'time_chip' => '3',
            'jackpot_type_id' => (string) $type->id,
            'jackpot_pct' => 5,
        ]);

        $pattern = BingoPattern::create([
            'num_id' => random_int(100, 250),
            'type_pattern' => 'UNIQUE',
            'name' => 'Patrón test ' . $boxes,
            'user_id' => null,
            'boxes' => $boxes,
            'status' => 'ACTIVE',
        ]);

        $round = BingoRound::create([
            'room_id' => $room->id,
            'room_config_id' => $config->id,
            'round' => 1,
            'prize_type' => 'PCT',
            'bingo_pattern_id' => $pattern->id,
            'status' => 'ACTIVE',
        ]);

        return ['room' => $room->fresh(), 'round' => $round, 'pattern' => $pattern];
    }
}
