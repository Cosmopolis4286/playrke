<?php

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Domains\Games\Bingo\Services\Payment\ExternalPlayerLotBuyerResolver;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\Roles\Player\External\ExternalPlayer;
use App\Models\Roles\Player\External\ExternalPlayerParticipation;
use App\Models\Roles\Player\External\UserPurchaseCode;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cobertura de la vista pública de juego para un ExternalPlayer (comprador
 * de cartones sin cuenta, ver App\Http\Controllers\ExternalPlayerGameController)
 * — mismo patrón de fixtures que Tests\Feature\Api\BingoTest (inserts
 * directos con FOREIGN_KEY_CHECKS=0, sin depender del flujo HTTP completo
 * de venta del vendedor).
 */
class ExternalPlayerGameTest extends TestCase
{
    use DatabaseTransactions;

    private static int $idCounter = 0;
    protected Country $country;

    protected User $creator;
    protected Currency $currency;

    protected function setUp() : void
    {
        parent::setUp();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        GameStatus::forgetCache();
        foreach (['ACTIVE', 'IN_PROGRESS', 'FINISHED'] as $code) {
            if (! GameStatus::where('code', $code)->exists()) {
                GameStatus::create(['code' => $code, 'label' => $code]);
            }
        }

        $this->currency = Currency::firstOrCreate(
            ['iso_code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'type' => 'FIAT', 'decimal_places' => 2, 'status' => 'ACTIVE'],
        );

        $this->country = Country::firstOrCreate(
            ['iso_code_2' => 'TC'],
            ['name' => 'Test Country', 'iso_code_3' => 'TCO', 'status' => 'ACTIVE'],
        );

        \App\Models\Game::firstOrCreate(['name' => 'BINGO'], ['status' => 'ACTIVE']);

        $this->creator = User::factory()->create(['country_id' => $this->country->id]);
    }

    protected function tearDown() : void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    /** @test */
    public function ambiguous_external_card_is_detected_and_never_assigned_to_the_seller() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $buyerA = $this->makeExternalPlayer($room, $roomUser, '+1000000091');
        $buyerB = $this->makeExternalPlayer($room, $roomUser, '+1000000092');
        $card = $this->makeCardForPlayer($room, $roomUser, $buyerA);

        // Un cartón histórico ligado a dos compradores no tiene beneficiario
        // inequívoco: nunca debe atribuirse al vendedor del room_user.
        ExternalPlayerParticipation::recordFor($buyerB->id, BingoCard::class, $card->id);

        $prize = new BingoCardPrize([
            'creator_user_id' => (string) $this->creator->id,
            'winning_card_id' => (string) $card->id,
            'local_amount' => 10,
        ]);

        $this->assertTrue($prize->hasExternalBeneficiary());
        $attributes = $prize->buildPaymentAttributes(null, 'pending', 'Beneficiario ambiguo');
        $this->assertNull($attributes['user_id']);
        $this->assertNull($attributes['external_player_id']);
    }

    /** @test */
    public function claiming_bingo_requires_the_phone_second_factor() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');

        $this->postJson("/bingo/external/{$player->link}/check-bingo")
            ->assertStatus(403)
            ->assertJsonPath('code', 'claim_verification_required');

        $this->postJson("/bingo/external/{$player->link}/verify-claim", ['phone_last4' => '0000'])
            ->assertStatus(422);

        $this->postJson("/bingo/external/{$player->link}/verify-claim", ['phone_last4' => '4567'])
            ->assertOk();

        // Verificado: el reclamo ya no se corta por el segundo factor.
        $this->postJson("/bingo/external/{$player->link}/check-bingo")
            ->assertOk()
            ->assertJsonPath('hasBingo', false);
    }

    /** @test */
    public function draw_state_is_accessible_without_authentication() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+1000000003');

        $response = $this->getJson("/bingo/external/{$player->link}/draw-state");

        $response->assertOk();
    }

    /** @test */
    public function expired_link_is_rejected() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+1000000002');
        $player->update(['expiration_date' => now()->subDay()]);

        $response = $this->get("/bingo/external/{$player->link}");

        $response->assertStatus(410);
    }

    // ─── Acceso público ─────────────────────────────────────────────────────

    /** @test */
    public function external_player_can_view_the_game_page_without_authentication() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+1000000001');
        $this->makeCardForPlayer($room, $roomUser, $player);

        $response = $this->get("/bingo/external/{$player->link}");

        $response->assertOk();
    }

    // ─── Separación de cartones por jugador (el bug que motivó esta feature) ──

    /** @test */
    public function external_player_only_sees_their_own_cards_not_other_buyers_from_same_seller() : void
    {
        $room = $this->makeRoom();
        // Ambos compradores comparten el MISMO BingoRoomUser (mismo vendedor,
        // misma sala) — exactamente el escenario que hacía imposible separar
        // cartones antes de ExternalPlayerParticipation.
        $roomUser = $this->makeSharedRoomUser($room);

        $playerA = $this->makeExternalPlayer($room, $roomUser, '+1000000004');
        $playerB = $this->makeExternalPlayer($room, $roomUser, '+1000000005');

        $cardA = $this->makeCardForPlayer($room, $roomUser, $playerA);
        $this->makeCardForPlayer($room, $roomUser, $playerA);
        $cardB = $this->makeCardForPlayer($room, $roomUser, $playerB);

        $responseA = $this->getJson("/bingo/external/{$playerA->link}/user-cards");
        $responseA->assertOk();
        $cardsA = collect($responseA->json('data'))->pluck('id')->map(fn ($id) => (string) $id);

        $this->assertCount(2, $cardsA);
        $this->assertTrue($cardsA->contains((string) $cardA->id));
        $this->assertFalse($cardsA->contains((string) $cardB->id));

        $responseB = $this->getJson("/bingo/external/{$playerB->link}/user-cards");
        $responseB->assertOk();
        $cardsB = collect($responseB->json('data'))->pluck('id')->map(fn ($id) => (string) $id);

        $this->assertCount(1, $cardsB);
        $this->assertTrue($cardsB->contains((string) $cardB->id));
    }

    /** @test */
    public function game_page_never_exposes_the_full_phone_number() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');

        $props = $this->get("/bingo/external/{$player->link}")->viewData('page')['props'];

        $this->assertArrayNotHasKey('phone', $props['externalPlayer']);
        // Nunca los últimos 4 dígitos: son la respuesta del segundo factor.
        $this->assertSame('+584•••••••••', $props['externalPlayer']['phone_masked']);
        $this->assertStringNotContainsString('4567', $props['externalPlayer']['phone_masked']);
        $this->assertTrue($props['externalPlayer']['claim_verification_required']);
        $this->assertStringNotContainsString('4567', json_encode($props));
    }

    /** @test */
    public function invalid_link_returns_404() : void
    {
        $response = $this->get('/bingo/external/this-link-does-not-exist-000000');

        $response->assertStatus(404);
    }

    /** @test */
    public function refund_buyer_resolver_rejects_a_lot_linked_to_multiple_external_players() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $buyerA = $this->makeExternalPlayer($room, $roomUser, '+1000000191');
        $buyerB = $this->makeExternalPlayer($room, $roomUser, '+1000000192');

        $cardA = $this->makeCardForPlayer($room, $roomUser, $buyerA);
        $cardB = $this->makeCardForPlayer($room, $roomUser, $buyerB);
        $lotId = $this->nextId();

        $cardA->update(['card_lot_id' => $lotId]);
        $cardB->update(['card_lot_id' => $lotId]);

        $lot = new BingoCardLot;
        $lot->id = $lotId;

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('varios compradores externos');

        app(ExternalPlayerLotBuyerResolver::class)->resolve($lot);
    }

    /** @test */
    public function verification_of_one_link_does_not_unlock_another_player() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $mine = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $other = $this->makeExternalPlayer($room, $roomUser, '+584249998888');

        $this->postJson("/bingo/external/{$mine->link}/verify-claim", ['phone_last4' => '4567'])->assertOk();

        $this->postJson("/bingo/external/{$other->link}/check-bingo")->assertStatus(403);
    }

    /** @test */
    public function wrong_second_factor_attempts_are_locked_out_per_ip() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $url = "/bingo/external/{$player->link}/verify-claim";

        for ($i = 0; $i < 5; $i++) {
            $this->postJson($url, ['phone_last4' => '000' . $i])->assertStatus(422);
        }

        // Bloqueado: ni siquiera el dígito correcto pasa mientras dure el bloqueo.
        $this->postJson($url, ['phone_last4' => '4567'])->assertStatus(429);
    }

    /** @test */
    public function someone_guessing_from_another_ip_cannot_lock_the_owner_out() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $url = "/bingo/external/{$player->link}/verify-claim";

        $attacker = ['REMOTE_ADDR' => '203.0.113.9'];
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables($attacker)->postJson($url, ['phone_last4' => '000' . $i])->assertStatus(422);
        }
        $this->withServerVariables($attacker)->postJson($url, ['phone_last4' => '4567'])->assertStatus(429);

        // El dueño, desde su red, sigue pudiendo verificar.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson($url, ['phone_last4' => '4567'])
            ->assertOk();
    }

    /** @test */
    public function the_per_player_ceiling_stops_distributed_guessing() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');

        for ($i = 0; $i < 50; $i++) {
            \Illuminate\Support\Facades\RateLimiter::hit('ext-claim:player:' . $player->id, 3600);
        }

        $this->postJson("/bingo/external/{$player->link}/verify-claim", ['phone_last4' => '4567'])->assertStatus(429);
    }

    /** @test */
    public function expired_link_page_tells_the_buyer_who_to_ask_for_a_new_one() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $player->update(['expiration_date' => now()->subDay()]);

        $response = $this->get("/bingo/external/{$player->link}");

        $response->assertStatus(410);
        $this->assertSame('Games/Bingo/ExternalLinkExpired', $response->viewData('page')['component']);
        $this->assertArrayHasKey('contact', $response->viewData('page')['props']);
        $this->assertStringNotContainsString('4121234567', json_encode($response->viewData('page')['props']));
    }

    /** @test */
    public function status_endpoint_returns_the_players_status_without_caching() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');

        $response = $this->getJson("/bingo/external/{$player->link}/status");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['pending_cards', 'rejected_cards', 'prizes', 'sold_by', 'commerce_name']]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /** @test */
    public function status_exposes_delivery_info_for_delivered_prizes() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $cardId = (string) $this->nextId();
        \App\Models\Roles\Player\External\ExternalPlayerParticipation::create([
            'external_player_id' => (string) $player->id,
            'participable_type' => \App\Domains\Games\Bingo\Models\Card\BingoCard::class,
            'participable_id' => $cardId,
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('bingo_card_prizes')->insert([
            'id' => (string) $this->nextId(), 'room_id' => (string) $room->id, 'creator_user_id' => (string) $this->creator->id,
            'room_user_id' => (string) $roomUser->id, 'card_lot_id' => (string) $this->nextId(), 'winning_card_id' => $cardId,
            'currency_id' => (string) $this->currency->id, 'round_id' => (string) $this->nextId(), 'external_player_id' => (string) $player->id,
            'status' => 'ACTIVE', 'prize_type' => 'full_house', 'winning_pattern' => 'full_house', 'usd_amount' => 5, 'local_amount' => 5,
            'prize_status' => 'claimed', 'claimed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $prize = $this->getJson("/bingo/external/{$player->link}/status")->assertOk()->json('data.prizes.0');

        $this->assertSame('claimed', $prize['status']);
        $this->assertNotNull($prize['delivered_at']);
        $this->assertFalse($prize['credited_to_account']);
    }

    /** @test */
    public function status_endpoint_rejects_unknown_and_expired_links() : void
    {
        $this->getJson('/bingo/external/this-link-does-not-exist-000000/status')->assertNotFound();

        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $player->update(['expiration_date' => now()->subDay()]);

        $this->getJson("/bingo/external/{$player->link}/status")->assertStatus(410);
    }

    /** @test */
    public function converted_buyer_is_invited_to_log_in_instead_of_registering() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');

        $before = $this->get("/bingo/external/{$player->link}")->viewData('page')['props']['externalPlayer'];
        $this->assertFalse($before['converted']);

        $player->update(['converted_user_id' => $this->creator->id]);

        $after = $this->get("/bingo/external/{$player->link}")->viewData('page')['props']['externalPlayer'];
        $this->assertTrue($after['converted']);
    }

    /** @test */
    public function phone_backfill_migration_normalizes_legacy_rows_and_is_idempotent() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+58 412-123 4567');

        $migration = require base_path('database/migrations/2026_12_21_110000_normalize_external_players_phone.php');
        $migration->up();
        $migration->up();

        $this->assertSame('+584121234567', $player->fresh()->phone);
    }

    /** @test */
    public function one_ip_cannot_sweep_many_links_past_the_per_ip_limit() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $ip = ['REMOTE_ADDR' => '192.0.2.77'];
        \Illuminate\Support\Facades\RateLimiter::clear('ip:192.0.2.77');

        // Enlaces inventados: cada uno tiene su propia cubeta por enlace, pero
        // la cubeta por IP es una sola.
        for ($i = 0; $i < 240; $i++) {
            $this->withServerVariables($ip)->getJson("/bingo/external/fake-link-{$i}/draw-state");
        }

        $this->withServerVariables($ip)->getJson("/bingo/external/{$player->link}/draw-state")->assertStatus(429);

        \Illuminate\Support\Facades\RateLimiter::clear('ip:192.0.2.77');
    }

    /** @test */
    public function claiming_has_its_own_stricter_per_link_limit() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $ip = ['REMOTE_ADDR' => '192.0.2.88'];
        \Illuminate\Support\Facades\RateLimiter::clear('claim-link:' . $player->link);

        for ($i = 0; $i < 10; $i++) {
            $this->withServerVariables($ip)->postJson("/bingo/external/{$player->link}/check-bingo")->assertStatus(403);
        }

        $this->withServerVariables($ip)->postJson("/bingo/external/{$player->link}/check-bingo")->assertStatus(429);

        \Illuminate\Support\Facades\RateLimiter::clear('claim-link:' . $player->link);
        \Illuminate\Support\Facades\RateLimiter::clear('claim-ip:192.0.2.88');
    }

    /** @test */
    public function a_converted_buyer_cannot_claim_bingo_through_the_public_link() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $player->update(['converted_user_id' => $this->creator->id]);

        // Aunque haya verificado el segundo factor, el reclamo va por la cuenta.
        $this->postJson("/bingo/external/{$player->link}/verify-claim", ['phone_last4' => '4567'])->assertOk();

        $this->postJson("/bingo/external/{$player->link}/check-bingo")
            ->assertStatus(403)
            ->assertJsonPath('code', 'account_required');

        $props = $this->get("/bingo/external/{$player->link}")->viewData('page')['props']['externalPlayer'];
        $this->assertFalse($props['claim_verification_required']);
    }

    /** @test */
    public function a_converted_buyer_can_still_view_the_game_and_their_status() : void
    {
        $room = $this->makeRoom();
        $roomUser = $this->makeSharedRoomUser($room);
        $player = $this->makeExternalPlayer($room, $roomUser, '+584121234567');
        $player->update(['converted_user_id' => $this->creator->id]);

        $this->get("/bingo/external/{$player->link}")->assertOk();
        $this->getJson("/bingo/external/{$player->link}/status")->assertOk();
        $this->getJson("/bingo/external/{$player->link}/user-cards")->assertOk();
    }

    private function makeCardForPlayer(BingoRoom $room, BingoRoomUser $roomUser, ExternalPlayer $player) : BingoCard
    {
        $card = BingoCard::create([
            'id' => BingoCard::generateSnowflakeId(),
            'room_id' => $room->id,
            'creator_user_id' => $this->creator->id,
            'room_user_id' => $roomUser->id,
            'card_lot_id' => $this->nextId(),
            'currency_id' => $this->currency->id,
            'serial_number' => 'BINGO-' . strtoupper(substr((string) Str::uuid(), 0, 8)),
            'card_numbers' => json_encode(['B' => [1, 2, 3, 4, 5]]),
            'card_hash' => hash('sha256', uniqid('', true)),
            'status' => BingoCard::STATUS_ACTIVE,
            'is_validated' => false,
            'is_custom_card' => false,
        ]);

        ExternalPlayerParticipation::recordFor($player->id, BingoCard::class, $card->id);

        return $card;
    }

    private function makeExternalPlayer(BingoRoom $room, BingoRoomUser $roomUser, string $phone) : ExternalPlayer
    {
        $purchaseCodeId = UserPurchaseCode::create([
            'first_name' => 'Test',
            'last_name' => 'Player',
            'country_id' => $this->country->id,
            'phone' => $phone,
            'purchase_code' => strtoupper(Str::random(8)),
            'status' => 'ACTIVE',
        ])->id;

        return ExternalPlayer::create([
            'game_id' => \App\Models\Game::getValueByName('BINGO', 'id'),
            'room_id' => (string) $room->id,
            'creator_user_id' => (string) $this->creator->id,
            'seller_user_id' => (string) $this->creator->id,
            'room_user_id' => (string) $roomUser->id,
            'link' => Str::random(28),
            'expiration_date' => now()->addDays(3),
            'country_id' => (string) $this->country->id,
            'currency_id' => (string) $this->currency->id,
            'first_name' => 'Test',
            'last_name' => 'Player',
            'identification' => null,
            'phone' => $phone,
            'purchase_code_id' => (string) $purchaseCodeId,
            'status' => 'ACTIVE',
        ]);
    }

    private function makeRoom(string $statusCode = 'ACTIVE') : BingoRoom
    {
        $roomId = $this->nextId();

        DB::table('bingo_rooms')->insert([
            'id' => $roomId,
            'uuid_code' => (string) Str::uuid(),
            'status_id' => GameStatus::codeToId($statusCode),
            'creator_user_id' => $this->creator->id,
            'paid_prizes' => 'N',
            'prize_pool' => 0,
            'full_house_prize' => 0,
            'serial_prize' => 0,
            'rke_commission' => 5,
            'room_commission' => 10,
            'seller_commission' => 0,
            'total_players' => 0,
            'total_cards' => 0,
            'total_sales' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('bingo_rooms_config')->insert([
            'id' => $this->nextId(),
            'room_id' => $roomId,
            'template_id' => null,
            'parent_automatic_id' => null,
            'is_scheduled' => 'N',
            'from_house' => 'N',
            'room_type_id' => $this->nextId(),
            'creator_user_id' => $this->creator->id,
            'connection_type_id' => $this->nextId(),
            'in_live' => 'N',
            'date' => now()->addDay()->toDateString(),
            'time' => now()->format('H:i:s'),
            'unix_date' => now()->addDay()->timestamp,
            'use_base_usd' => 1,
            'card_price_usd' => 10.00,
            'allowed_currencies' => json_encode([$this->currency->id]),
            'prize_pool_type_id' => $this->nextId(),
            'rounds' => '1',
            'use_serials' => 0,
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return BingoRoom::find($roomId);
    }

    private function makeSharedRoomUser(BingoRoom $room) : BingoRoomUser
    {
        return BingoRoomUser::create([
            'room_id' => $room->id,
            'user_id' => $this->creator->id,
            'role' => BingoRoomUser::ROLE_PLAYER,
            'cards_purchased' => 0,
            'winner' => 'N',
        ]);
    }

    private function nextId() : string
    {
        return (string) (300000000000000000 + (++self::$idCounter));
    }
}
