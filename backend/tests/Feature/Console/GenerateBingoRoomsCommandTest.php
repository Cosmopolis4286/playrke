<?php

namespace Tests\Feature\Console;

use App\Domains\Games\Bingo\Models\Card\CardPrice\BingoCardPrice;
use App\Domains\Games\Bingo\Models\Creator\BingoCreator;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomAutomatic;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Models\Round\BingoRound;
use App\Domains\Games\Bingo\Models\Round\BingoRoundPrize;
use App\Domains\Games\Bingo\Services\Room\Automatic\AutoGenerateBingoRoomsService;
use App\Models\Games\Common\Utils\GameStatus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GenerateBingoRoomsCommandTest extends TestCase
{
    use DatabaseTransactions;

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private static int $idCounter = 0;

    // ─── Setup ────────────────────────────────────────────────────────────────

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $this->seedGameStatuses();
    }

    protected function tearDown() : void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    // ─── Command tests ────────────────────────────────────────────────────────

    #[Test]
    public function command_is_registered_and_runs_successfully() : void
    {
        $this->artisan('generate:bingo-rooms')->assertExitCode(0);
    }

    #[Test]
    public function command_logs_execution_on_success() : void
    {
        $this->artisan('generate:bingo-rooms');

        $this->assertDatabaseHas('command_logs', [
            'command' => 'generate:bingo-rooms',
            'status' => 'SUCCESS',
        ]);
    }

    #[Test]
    public function command_output_mentions_success() : void
    {
        $this->artisan('generate:bingo-rooms')
            ->expectsOutputToContain('exitosamente')
            ->assertExitCode(0);
    }

    #[Test]
    public function generated_private_room_gets_a_unique_code_while_the_previous_one_is_open() : void
    {
        $privateType = \App\Models\Games\Common\Room\RoomType::firstOrCreate(['code' => 'PRIVATE'], ['label' => 'Privada']);
        $this->makeTemplate(['room_type_id' => (string) $privateType->id, 'access_code' => 'FIESTA', 'room_password' => 'x']);
        $this->makeTemplate(['room_type_id' => (string) $privateType->id, 'access_code' => 'FIESTA', 'room_password' => 'x']);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $codes = BingoRoom::with('config')->get()->pluck('config.access_code');
        $this->assertCount(2, $codes);
        $this->assertCount(2, $codes->unique(), 'Dos salas privadas abiertas nunca comparten código');
        $this->assertContains('FIESTA', $codes);
    }

    #[Test]
    public function service_config_has_template_relation() : void
    {
        $template = $this->makeTemplate();

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $config = BingoRoomConfig::first();
        $relatedTemplate = $config->parentAutomatic;

        $this->assertNotNull($relatedTemplate);
        $this->assertInstanceOf(BingoRoomAutomatic::class, $relatedTemplate);
        $this->assertEquals($template->id, $relatedTemplate->id);
    }

    #[Test]
    public function service_copies_private_access_to_the_generated_room() : void
    {
        $privateType = \App\Models\Games\Common\Room\RoomType::firstOrCreate(['code' => 'PRIVATE'], ['label' => 'Privada']);
        $hash = \Illuminate\Support\Facades\Hash::make('secreta123');
        $host = $this->nextId();
        $template = $this->makeTemplate([
            'room_type_id' => (string) $privateType->id,
            'access_code' => 'FIESTA',
            'room_password' => $hash,
            'host_user_id' => $host,
        ]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $config = BingoRoom::sole()->config;
        $this->assertSame('FIESTA', $config->access_code);
        $this->assertSame($hash, $config->room_password);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('secreta123', $config->room_password));
        $this->assertSame($host, (string) $config->host_user_id);
    }

    #[Test]
    public function service_copies_live_presenter_mode_and_stream_to_the_generated_room() : void
    {
        $this->makeTemplate([
            'draw_pacing' => 'HOST',
            'live_stream_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        ]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $config = BingoRoom::sole()->config;
        $this->assertSame('HOST', $config->draw_pacing);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $config->live_stream_url);
    }

    // ─── Serials config ───────────────────────────────────────────────────────

    #[Test]
    public function service_copies_serials_config_to_room_config() : void
    {
        $this->makeTemplate([
            'use_serials' => true,
            'serials_pct' => 15.00,
            'num_serials' => 10,   // varchar(2) in migration — max "99"
        ]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $config = BingoRoomConfig::first();
        $this->assertTrue((bool) $config->use_serials);
        $this->assertEquals(15.00, (float) $config->serials_pct);
        $this->assertEquals(10, (int) $config->num_serials);
    }

    #[Test]
    public function service_creates_bingo_creator_for_room() : void
    {
        $template = $this->makeTemplate();

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $room = BingoRoom::first();
        $creator = BingoCreator::where('room_id', $room->id)->first();

        $this->assertNotNull($creator);
        $this->assertEquals($template->creator_user_id, $creator->user_id);
        $this->assertEquals((float) $template->room_commission, (float) $creator->creator_commission);
        $this->assertEquals('ACTIVE', $creator->status);
    }

    // ─── Room creation ────────────────────────────────────────────────────────

    #[Test]
    public function service_creates_bingo_room_from_active_template() : void
    {
        $template = $this->makeTemplate();

        $result = app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertTrue($result);
        $this->assertEquals(1, BingoRoom::count());

        $room = BingoRoom::first();
        $inactiveId = GameStatus::where('code', 'INACTIVE')->value('id');
        $this->assertEquals($inactiveId, $room->status_id);
        $this->assertEquals($template->creator_user_id, $room->creator_user_id);
        $this->assertEquals((float) $template->rke_commission, (float) $room->rke_commission);
        $this->assertEquals((float) $template->room_commission, (float) $room->room_commission);
        $this->assertEquals('Y', $room->config->is_scheduled);
    }

    // ─── Card prices ──────────────────────────────────────────────────────────

    #[Test]
    public function service_creates_card_prices_per_currency() : void
    {
        $template = $this->makeTemplate();
        $currencyId1 = $this->nextId();
        $currencyId2 = $this->nextId();
        $this->addCardPrices($template, [$currencyId1 => 10.00, $currencyId2 => 35000.00]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $room = BingoRoom::first();
        $this->assertNotNull($room, 'Room should be created');
        $this->assertEquals(2, BingoCardPrice::where('room_id', $room->id)->count());

        $p1 = BingoCardPrice::where('room_id', $room->id)->where('currency_id', $currencyId1)->first();
        $this->assertEquals(10.00, (float) $p1->card_price);

        $p2 = BingoCardPrice::where('room_id', $room->id)->where('currency_id', $currencyId2)->first();
        $this->assertEquals(35000.00, (float) $p2->card_price);
    }

    #[Test]
    public function service_creates_config_with_correct_fields() : void
    {
        $template = $this->makeTemplate([
            'use_base_usd' => true,
            'card_price_usd' => 5.00,
            'usd_exchange_round_step' => 0.50,
            'jackpot_pct' => 20.00,
            'rounds' => 2,
            'rounds_pct' => 80.00,
        ]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $config = BingoRoomConfig::first();

        $this->assertNotNull($config);
        $this->assertEquals($template->room_type_id, $config->room_type_id);
        $this->assertEquals($template->connection_type_id, $config->connection_type_id);
        $this->assertEquals($template->prize_pool_type_id, $config->prize_pool_type_id);
        $this->assertTrue((bool) $config->use_base_usd);
        $this->assertEquals(5.00, (float) $config->card_price_usd);
        $this->assertEquals(0.50, (float) $config->usd_exchange_round_step);
        $this->assertEquals(20.00, (float) $config->jackpot_pct);
        $this->assertEquals(2, (int) $config->rounds);
        $this->assertEquals(80.00, (float) $config->rounds_pct);
        $this->assertEquals(
            Carbon::now('UTC')->format('Y-m-d'),
            $config->date->format('Y-m-d'),
        );
    }

    #[Test]
    public function service_creates_config_with_is_scheduled_automatic() : void
    {
        $template = $this->makeTemplate();

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $config = BingoRoomConfig::first();
        $this->assertEquals('Y', $config->is_scheduled);
        $this->assertEquals($template->id, $config->template_id);
        $this->assertEquals($template->id, $config->parent_automatic_id);
    }

    // ─── Rounds: FIXED ────────────────────────────────────────────────────────

    #[Test]
    public function service_creates_fixed_round_prizes_per_currency() : void
    {
        $currencyId1 = $this->nextId();
        $currencyId2 = $this->nextId();

        $template = $this->makeTemplate(['rounds' => 1]);
        $this->addRoundConfig(
            $template,
            ['FIXED'],
            [$this->nextId()],
            [[$currencyId1 => 100.00, $currencyId2 => 350000.00]],
        );

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $round = BingoRound::first();
        $this->assertNotNull($round, 'Round should be created');
        $this->assertEquals('FIXED', $round->prize_type);

        $prizes = BingoRoundPrize::where('bingo_round_id', $round->id)->get();
        $this->assertEquals(2, $prizes->count());

        $p1 = $prizes->firstWhere('currency_id', $currencyId1);
        $this->assertEquals(100.00, (float) $p1->prize_value);

        $p2 = $prizes->firstWhere('currency_id', $currencyId2);
        $this->assertEquals(350000.00, (float) $p2->prize_value);
    }

    #[Test]
    public function service_creates_multiple_rooms_for_multiple_templates() : void
    {
        $this->makeTemplate();
        $this->makeTemplate();

        $result = app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertTrue($result);
        $this->assertEquals(2, BingoRoom::count());
        $this->assertEquals(2, BingoRoomConfig::count());
    }

    // ─── Rounds: multiple ────────────────────────────────────────────────────

    #[Test]
    public function service_creates_multiple_rounds_in_correct_order() : void
    {
        $template = $this->makeTemplate(['rounds' => 3]);
        $this->addRoundConfig(
            $template,
            ['PCT', 'PCT', 'PCT'],
            [$this->nextId(), $this->nextId(), $this->nextId()],
            [30.00, 30.00, 40.00],
        );

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $rounds = BingoRound::orderBy('round')->get();
        $this->assertEquals(3, $rounds->count());
        $this->assertEquals(1, $rounds[0]->round);
        $this->assertEquals(2, $rounds[1]->round);
        $this->assertEquals(3, $rounds[2]->round);

        $prizes = BingoRoundPrize::whereIn('bingo_round_id', $rounds->pluck('id'))->get();
        $this->assertEquals(3, $prizes->count());
    }

    #[Test]
    public function service_creates_no_card_prices_when_template_has_none() : void
    {
        $this->makeTemplate();

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertEquals(0, BingoCardPrice::count());
    }

    #[Test]
    public function service_creates_no_rounds_when_template_has_no_round_config() : void
    {
        $this->makeTemplate(['rounds' => 2]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertEquals(0, BingoRound::count());
    }

    // ─── Rounds: OTHER ────────────────────────────────────────────────────────

    #[Test]
    public function service_creates_other_round_with_prize_reference() : void
    {
        $prizeId = $this->nextId();
        $template = $this->makeTemplate(['rounds' => 1]);
        $this->addRoundConfig(
            $template,
            ['OTHER'],
            [$this->nextId()],
            [['prizeId' => $prizeId, 'prizeName' => 'Viaje a París']],
        );

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $round = BingoRound::first();
        $this->assertEquals('OTHER', $round->prize_type);

        $prize = BingoRoundPrize::where('bingo_round_id', $round->id)->first();
        $this->assertNull($prize->currency_id);
        $this->assertEquals($prizeId, $prize->prize_id);
        $this->assertEquals('Viaje a París', $prize->prize_description);
    }

    // ─── Rounds: PCT ─────────────────────────────────────────────────────────

    #[Test]
    public function service_creates_pct_round_with_prize() : void
    {
        $template = $this->makeTemplate(['rounds' => 1]);
        $patternId = $this->nextId();
        $this->addRoundConfig($template, ['PCT'], [$patternId], [80.00]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $round = BingoRound::first();
        $this->assertNotNull($round);
        $this->assertEquals(1, $round->round);
        $this->assertEquals('PCT', $round->prize_type);
        $this->assertEquals($patternId, $round->bingo_pattern_id);
        $this->assertEquals('ACTIVE', $round->status);

        $prize = BingoRoundPrize::where('bingo_round_id', $round->id)->first();
        $this->assertNotNull($prize);
        $this->assertNull($prize->currency_id);
        $this->assertEquals(80.00, (float) $prize->prize_value);
    }

    #[Test]
    public function service_does_not_seed_prize_pool_for_accumulative_template() : void
    {
        $accTypeId = $this->nextId();
        DB::table('prize_pool_types')->insert(['id' => $accTypeId, 'game_id' => '1', 'code' => 'ACCUMULATIVE', 'label' => 'Bote Acumulativo', 'status' => 'ACTIVE']);
        // Monto residual en la plantilla: no debe sembrarse en un bote acumulativo.
        $this->makeTemplate(['prize_pool_type_id' => $accTypeId, 'amount_added_prize_pool' => 150]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertEquals(0.0, (float) BingoRoom::first()->prize_pool);
    }

    // ─── Template filtering ───────────────────────────────────────────────────

    #[Test]
    public function service_returns_false_when_no_active_templates() : void
    {
        $result = app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertFalse($result);
        $this->assertEquals(0, BingoRoom::count());
    }

    #[Test]
    public function service_seeds_initial_prize_pool_from_fixed_template() : void
    {
        $fixedTypeId = $this->nextId();
        DB::table('prize_pool_types')->insert(['id' => $fixedTypeId, 'game_id' => '1', 'code' => 'FIXED', 'label' => 'Bote Fijo', 'status' => 'ACTIVE']);
        $this->makeTemplate(['prize_pool_type_id' => $fixedTypeId, 'amount_added_prize_pool' => 150]);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertEquals(150.0, (float) BingoRoom::first()->prize_pool);
    }

    #[Test]
    public function service_skips_empty_card_price_entries() : void
    {
        $template = $this->makeTemplate();
        $currencyId1 = $this->nextId();
        $this->addCardPrices($template, [$currencyId1 => 10.00, $this->nextId() => '']);

        app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $room = BingoRoom::first();
        $this->assertEquals(1, BingoCardPrice::where('room_id', $room->id)->count());
    }

    #[Test]
    public function service_skips_inactive_templates() : void
    {
        $this->makeTemplate(['status' => BingoRoomAutomatic::STATUS_INACTIVE]);

        $result = app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertFalse($result);
        $this->assertEquals(0, BingoRoom::count());
    }

    #[Test]
    public function service_skips_templates_not_scheduled_today() : void
    {
        $now = Carbon::now('UTC');
        $otherDay = strtolower($now->copy()->addDay()->englishDayOfWeek);

        $this->makeTemplate(['recurrence_days' => [$otherDay]]);

        $result = app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertFalse($result);
        $this->assertEquals(0, BingoRoom::count());
    }

    #[Test]
    public function service_skips_templates_outside_time_window() : void
    {
        $futureTime = Carbon::now('UTC')->addHours(2)->format('H:i:s');

        $this->makeTemplate(['game_time' => $futureTime]);

        $result = app(AutoGenerateBingoRoomsService::class)->createBingoRooms();

        $this->assertFalse($result);
        $this->assertEquals(0, BingoRoom::count());
    }

    /**
     * BingoRoomAutomatic::getCardPricesConfig() lee directamente de las
     * columnas JSON `card_currencies`/`card_prices` de bingo_rooms_automatic
     * — no existe (ni existió nunca) una tabla `bingo_card_price_automatic`
     * satélite; el código de producción real nunca la referencia.
     */
    private function addCardPrices(BingoRoomAutomatic $template, array $cardPrices) : void
    {
        $template->update([
            'card_currencies' => array_keys($cardPrices),
            'card_prices' => $cardPrices,
        ]);
    }

    /**
     * BingoRoomAutomatic::getRoundsConfig() lee directamente de la columna
     * JSON `rounds_config` (un solo array con las 3 claves) de
     * bingo_rooms_automatic — no existe una tabla `bingo_rounds_automatic`
     * satélite; el código de producción real nunca la referencia.
     */
    private function addRoundConfig(
        BingoRoomAutomatic $template,
        array $prizeTypes,
        array $bingoPatterns,
        array $prizeValues,
    ) : void {
        $template->update([
            'rounds_config' => [
                'prize_types' => $prizeTypes,
                'bingo_patterns' => $bingoPatterns,
                'prize_values' => $prizeValues,
            ],
        ]);
    }

    /**
     * Creates a BingoRoomAutomatic template directly via DB (bypasses SnowflakeId boot).
     */
    private function makeTemplate(array $overrides = []) : BingoRoomAutomatic
    {
        $now = Carbon::now('UTC');

        $defaults = [
            'id' => $this->nextId(),
            'status' => BingoRoomAutomatic::STATUS_ACTIVE,
            'recurrence_days' => json_encode([strtolower($now->englishDayOfWeek)]),
            'game_time' => $now->format('H:i:s'),
            'room_type_id' => $this->nextId(),
            'connection_type_id' => $this->nextId(),
            'prize_pool_type_id' => $this->nextId(),
            'creator_user_id' => $this->nextId(),
            'rke_commission' => 5.00,
            'room_commission' => 10.00,
            'allowed_currencies' => json_encode(['USD']),
            'use_base_usd' => 0,
            'card_price_usd' => null,
            'usd_exchange_round_step' => null,
            'amount_added_prize_pool' => null,
            'time_chip' => '60',
            'rounds' => 1,
            'rounds_pct' => 100.00,
            'use_serials' => 0,
            'serials_pct' => null,
            'num_serials' => null,
            'jackpot_pct' => null,
            'in_live' => 'N',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // Merge overrides, JSON-encoding array values as needed
        foreach ($overrides as $key => $value) {
            if (is_array($value)) {
                $defaults[$key] = json_encode($value);
            } elseif (is_bool($value)) {
                $defaults[$key] = $value ? 1 : 0;
            } else {
                $defaults[$key] = $value;
            }
        }

        DB::table('bingo_rooms_automatic')->insert($defaults);

        return BingoRoomAutomatic::find($defaults['id']);
    }

    private function nextId() : string
    {
        // Generate unique numeric IDs that won't overflow MySQL BIGINT
        return (string) (100000000000000000 + (++self::$idCounter));
    }

    private function seedGameStatuses() : void
    {
        $statuses = ['ACTIVE', 'INACTIVE', 'DELETED', 'CLOSED', 'IN_PROGRESS', 'FINISHED', 'REFUND', 'OFFLINE'];
        foreach ($statuses as $code) {
            if (! GameStatus::where('code', $code)->exists()) {
                GameStatus::create(['code' => $code, 'label' => $code]);
            }
        }
    }
}
