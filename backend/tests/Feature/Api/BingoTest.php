<?php

namespace Tests\Feature\Api;

use App\Domains\Games\Bingo\Models\Card\BingoCard;
use App\Domains\Games\Bingo\Models\Draw\BingoDraw;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Domains\Wallet\Models\Wallet;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Cobertura HTTP del dominio Bingo real.
 *
 * Reescrito por completo: el archivo original probaba un API REST inexistente
 * (`/api/bingo/*`, modelo `App\Models\BingoCtns`, columna `bingo_rooms.status`
 * como string libre, `card_price` directo en la sala). Esa superficie nunca
 * llegó a activarse — `routes/api.php` está 100% comentado — y el dominio real
 * vive en `routes/modules/games/bingo.php`, cargado desde `web.php` (sin
 * prefijo /api), con controladores Inertia + JSON puntual, protegidos por
 * `auth` + `multiPermission` + policies (`BingoRoomPolicy`), no simple `auth`.
 *
 * Mapeo de los 16 casos originales -> arquitectura real:
 * - Listar salas / filtrar por status  -> bingo-rooms.index (Inertia, admin) +
 *   summary-data (JSON, filtros server-side) usando status_id real (FK a game_status).
 * - Detalle de sala                    -> bingo-rooms.show (JSON, admin).
 * - Comprar cartones                   -> bingo-game-rooms.player-buy
 *   (BingoCardGenerateService::playerBuyFromGameRooms), rol 'player' + wallet.
 * - Ver cartones propios               -> bingo.user-cards (requiere pertenecer a la sala).
 * - Ver sorteo actual / números cantados -> bingo.draw-state (requiere pertenecer a la sala).
 * - Verificar ganador                  -> bingo.check-bingo (por sala+usuario, no por cartón).
 * - Historial                          -> bingo.my-games (Inertia) — ya no es JSON con `success`.
 * - Cantidad de compra 1-10            -> ahora es 1-40 (BingoRoomController::playerBuyFromGameRooms()).
 * - Bloquear invitados                 -> redirect a login (302), no 401 JSON (rutas web, no API).
 *
 * Funcionalidad removida del dominio (documentada en el reporte, no aquí):
 * - No existe verificación de ganador POR CARTÓN individual; check-bingo evalúa
 *   todos los cartones del usuario autenticado en la sala.
 *
 * "Insufficient balance" y el resto de errores de BingoCardGenerateService ya no
 * lanzan \DomainException global (mapeada a 500) -- ahora usan
 * BingoCardGenerateException (App\Exceptions\Domain\DomainException real), resuelta
 * por Handler::renderDomainException() a un status HTTP semántico (422/404/403/400).
 */
class BingoTest extends TestCase
{
    use DatabaseTransactions;

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private static int $idCounter = 0;
    protected Country $country;
    protected Currency $currency;

    protected User $user;

    protected function setUp() : void
    {
        parent::setUp();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        $this->seedGameStatuses();
        $this->seedRolesAndPermissions();

        $this->currency = Currency::firstOrCreate(
            ['iso_code' => 'USD'],
            ['symbol' => '$', 'name' => 'US Dollar', 'type' => 'FIAT', 'decimal_places' => 2, 'status' => 'ACTIVE'],
        );

        $this->country = Country::firstOrCreate(
            ['iso_code_2' => 'TC'],
            ['name' => 'Test Country', 'iso_code_3' => 'TCO', 'status' => 'ACTIVE'],
        );

        // BingoCardGenerationService::generateCards() resuelve Game::getValueByName('BINGO', 'id')
        // para registrar la moneda en currencies_game_rooms -- sin esta fila, 'game_id' llega NULL
        // y viola la constraint NOT NULL de la tabla.
        \App\Models\Game::firstOrCreate(['name' => 'BINGO'], ['status' => 'ACTIVE']);

        $this->user = User::factory()->create(['country_id' => $this->country->id]);
    }

    protected function tearDown() : void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    /** @test */
    public function a_purchase_waits_for_the_players_other_spending_and_is_rejected_if_it_does_not_finish()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 100);

        // Otro gasto del mismo jugador (otra sala o Trivia) tiene el candado y no termina.
        $held = \Illuminate\Support\Facades\Cache::lock('responsible-gaming:spend:' . $player->id, 60);
        $this->assertTrue($held->get());

        // Sin esperar los 10 s reales del bloqueo.
        config(['bingo.responsible_gaming_lock_wait_seconds' => 0]);

        $this->actingAs($player)->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertStatus(409)->assertJsonPath('error_code', 'BINGO_CARD_PURCHASE_IN_PROGRESS');
        $this->assertEqualsWithDelta(100.0, (float) $wallet->fresh()->balance, 0.001, 'No se cobró nada.');

        $held->release();
        $this->actingAs($player)->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])->assertOk();
    }

    /** @test */
    public function admin_can_filter_rooms_by_status()
    {
        $admin = $this->makeAdmin();
        $this->makeRoom(['status_code' => 'ACTIVE']);
        $this->makeRoom(['status_code' => 'FINISHED']);

        // BingoRoomRepository::paginateSummaryGameRooms() filtra por status.code
        // (whereHas('status', ...->where('code', $filters['status']))), no por
        // status_id — el filtro va por el código de texto, no por el id numérico.
        $response = $this->actingAs($admin)
            ->getJson('/bingo-rooms/summary-data?status=ACTIVE');

        $response->assertOk();

        $pagination = $response->json('pagination');
        $this->assertEquals(1, $pagination['total']);
    }

    // ─── Listado de salas (admin) ──────────────────────────────────────────────

    /** @test */
    public function admin_can_get_list_of_rooms()
    {
        $admin = $this->makeAdmin();
        $this->makeRoom();
        $this->makeRoom();
        $this->makeRoom();

        $response = $this->actingAs($admin)
            ->getJson('/bingo-rooms/summary-data');

        // handleServiceJson() esparce el array del servicio junto a 'success' --
        // summaryData() devuelve ['rooms' => ['columns','rows'], 'pagination' => [...]]
        // a nivel raíz, no anidado bajo 'data'.
        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'rooms' => ['columns', 'rows'],
                'pagination' => ['total', 'per_page', 'current_page', 'last_page'],
            ]);

        $this->assertEquals(3, $response->json('pagination.total'));
    }

    /** @test */
    public function admin_can_get_single_room_details()
    {
        $admin = $this->makeAdmin();
        $room = $this->makeRoom();

        $response = $this->actingAs($admin)
            ->getJson("/bingo-rooms/{$room->hashed_id}/show");

        // BingoRoomResource expone 'id' como hashed_id, no el snowflake crudo.
        $response->assertOk()
            ->assertJsonPath('data.id', $room->hashed_id);
    }

    /** @test */
    public function an_idempotency_key_cannot_be_reused_for_a_different_purchase()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeWallet($player, 100);
        $url = "/bingo/game-rooms/{$room->hashed_id}/player-buy";
        $headers = ['Idempotency-Key' => 'intento-compra-0002'];

        $this->actingAs($player)->postJson($url, ['card_count' => 1], $headers)->assertOk();
        $this->actingAs($player)->postJson($url, ['card_count' => 3], $headers)->assertStatus(422);
        $this->actingAs($player)->postJson($url, ['card_count' => 1], ['Idempotency-Key' => 'corta'])->assertStatus(422);
    }

    /** @test */
    public function custom_card_surcharge_is_kept_in_lot_sale_amount()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['allow_custom_card' => true, 'custom_card_mode' => 'paid', 'custom_card_price_pct' => 50]);
        $wallet = $this->makeWallet($player, 100);
        $matrix = \App\Domains\Games\Bingo\ValueObjects\BingoVariant::generateCardMatrix('BINGO_75');

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1, 'custom_numbers' => [$matrix]])
            ->assertOk();

        $charged = round(100 - (float) $wallet->fresh()->balance, 2);
        $lot = \App\Domains\Games\Bingo\Models\Card\BingoCardLot::where('room_id', $room->id)->first();
        $this->assertEquals($charged, (float) $lot->sale_amount);
        $this->assertSame(1, (int) $lot->custom_count);
        $this->assertEquals(round($charged - 10, 2), (float) $lot->custom_surcharge_amount);
        $this->assertEquals(0.0, (float) $lot->special_surcharge_amount);
    }

    /** @test */
    public function custom_stats_report_special_cards_and_surcharges()
    {
        config(['bingo.special_card_surcharge_pct' => 25]);
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['allow_special_card' => true, 'max_special_cards' => 2]);
        $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2, 'special_count' => 2])
            ->assertOk();

        $this->actingAs($this->makeAdmin())
            ->getJson("/bingo-rooms/{$room->hashed_id}/cards/custom-stats")
            ->assertOk()
            ->assertJsonPath('special', 2)
            ->assertJsonPath('special_pct', 100)
            ->assertJsonPath('special_surcharge_usd', 5)
            ->assertJsonPath('surcharge_total_usd', 5);
    }

    /** @test */
    public function demo_room_cards_are_free_and_move_no_money()
    {
        // Sala DEMO creada por el propio jugador (único que la ve, junto con admin).
        $player = $this->makePlayer();
        $room = $this->makeRoom(
            ['creator_user_id' => $player->id, 'rke_commission' => 5, 'room_commission' => 10],
            ['creator_user_id' => $player->id, 'room_type_id' => $this->roomTypeId('DEMO'), 'card_price_usd' => 10.00],
        );
        $wallet = $this->makeWallet($player, 100);

        $response = $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2]);

        $response->assertOk();
        $this->assertEquals(100.0, (float) $wallet->fresh()->balance, 'DEMO no debita la billetera');
        $this->assertEquals(2, BingoCard::where('room_id', $room->id)->count());

        $fresh = $room->fresh();
        $this->assertSame(2, (int) $fresh->total_cards);
        $this->assertEquals(0.0, (float) $fresh->total_sales);
        $this->assertEquals(0.0, (float) $fresh->prize_pool);

        $lot = \App\Domains\Games\Bingo\Models\Card\BingoCardLot::where('room_id', $room->id)->firstOrFail();
        $this->assertEquals(0.0, (float) $lot->sale_amount);
        $this->assertSame('demo', $lot->financial_breakdown['channel'] ?? null);

        $this->assertSame(0, DB::table('wallet_movements')->where('wallet_id', $wallet->id)->count());
        $this->assertSame(0, DB::table('platform_receivables')->where('room_id', $room->id)->count());
        $this->assertSame(0, DB::table('bingo_creator_sales')->where('room_id', $room->id)->count());
    }

    /** @test */
    public function demo_room_is_closed_to_other_players()
    {
        $room = $this->makeRoom([], ['room_type_id' => $this->roomTypeId('DEMO')]);
        $player = $this->makePlayer();
        $wallet = $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertStatus(404);

        $this->assertEquals(100.0, (float) $wallet->fresh()->balance);
    }

    /** @test */
    public function draw_state_contains_only_numbers_from_the_current_round()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeRoomUser($room, $player, 1);

        $configId = DB::table('bingo_rooms_config')->where('room_id', $room->id)->value('id');
        $patternId = $this->nextId();
        DB::table('bingo_patterns')->insert([
            'id' => $patternId,
            'default_pattern' => 'N',
            'num_id' => 31,
            'type_pattern' => 'UNIQUE',
            'name' => 'Test pattern',
            'user_id' => $this->user->id,
            'boxes' => '1;2;3',
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $previousRoundId = $this->nextId();
        $currentRoundId = $this->nextId();
        foreach ([
            [$previousRoundId, 1, 'FINISHED'],
            [$currentRoundId, 2, 'IN_PROGRESS'],
        ] as [$roundId, $number, $status]) {
            DB::table('bingo_rounds')->insert([
                'id' => $roundId,
                'room_id' => $room->id,
                'room_config_id' => $configId,
                'round' => $number,
                'bingo_pattern_id' => $patternId,
                'prize_type' => 'PCT',
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ([[$previousRoundId, 7], [$currentRoundId, 42]] as [$roundId, $chip]) {
            BingoDraw::create([
                'room_id' => $room->id,
                'round_id' => $roundId,
                'chip' => (string) $chip,
                'code' => 'B-' . $chip,
                'time' => 0,
                'status' => 'FINISHED',
            ]);
        }

        Cache::forget("bingo:draw-state:draw:{$room->id}");
        Cache::forget("bingo:draw-state:draw:{$room->id}:{$currentRoundId}");

        $response = $this->actingAs($player)
            ->getJson("/bingo/{$room->hashed_id}/draw-state");

        $response->assertOk();
        $this->assertSame([42], $response->json('draw'));
    }

    /** @test */
    public function failed_player_purchase_does_not_block_a_retry()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 5); // insuficiente para 1 cartón (10)
        Cache::flush();

        $url = "/bingo/game-rooms/{$room->hashed_id}/player-buy";
        $this->actingAs($player)->postJson($url, ['card_count' => 1])->assertStatus(422);

        $wallet->update(['balance' => 100]);
        $this->actingAs($player)->postJson($url, ['card_count' => 1])->assertOk();
    }

    /**
     * Punta a punta: compra con billetera → sorteo → ganador → premio → sala
     * FINISHED. El patrón de la ronda es solo la casilla libre (N3): cualquier
     * cartón lo completa con la primera ficha, así el sorteo termina antes del
     * bucle de fichas (que duerme time_chip segundos entre fichas; con
     * time_chip vacío y APP_ENV=testing caería al fallback de 5 s) y el
     * resultado es determinista pese a la secuencia aleatoria.
     *
     * @test
     */
    public function full_draw_from_wallet_purchase_to_finished_room()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['game_variant' => 'BINGO_75']);
        $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertOk();

        $card = BingoCard::where('room_id', $room->id)->sole();

        $pattern = \App\Domains\Games\Bingo\Models\Pattern\BingoPattern::create([
            'num_id' => random_int(100, 250),
            'type_pattern' => 'UNIQUE',
            'name' => 'Solo casilla libre (test)',
            'user_id' => null,
            'boxes' => 'N3',
            'status' => 'ACTIVE',
        ]);
        $round = \App\Domains\Games\Bingo\Models\Round\BingoRound::create([
            'room_id' => $room->id,
            'room_config_id' => $room->config->id,
            'round' => 1,
            'prize_type' => 'PCT',
            'bingo_pattern_id' => $pattern->id,
            'status' => 'ACTIVE',
        ]);

        $result = app(\App\Domains\Games\Bingo\Services\Game\BingoDrawService::class)->startDraw($room->fresh());

        $this->assertTrue($result['success']);
        $this->assertCount(1, $result['winners']);
        $this->assertSame((string) $card->id, $result['winners'][0]['card_id']);
        $this->assertSame(BingoCard::STATUS_WINNER, (int) $card->fresh()->status);

        $prizes = \App\Domains\Games\Bingo\Models\Card\CardPrize\BingoCardPrize::where('round_id', $round->id)->get();
        $this->assertCount(1, $prizes);
        $this->assertSame((string) $card->id, (string) $prizes->first()->winning_card_id);

        $this->assertSame('FINISHED', $round->fresh()->status);
        $this->assertSame('FINISHED', $room->fresh()->load('status')->status->code);
        $this->assertNotNull($room->fresh()->finished_at);
    }

    /** @test */
    public function global_player_metrics_are_admin_only_and_aggregate_across_rooms()
    {
        $player = $this->makePlayer();
        $roomA = $this->makeRoom();
        $roomB = $this->makeRoom();
        $this->makeWallet($player, 100);

        foreach ([$roomA, $roomB] as $r) {
            $this->actingAs($player)
                ->postJson("/bingo/game-rooms/{$r->hashed_id}/player-buy", ['card_count' => 1])
                ->assertOk();
        }

        // Un jugador no ve el reporte global.
        $this->actingAs($player)->getJson('/bingo/player-metrics-data')->assertForbidden();

        $this->actingAs($this->makeAdmin())
            ->getJson('/bingo/player-metrics-data')
            ->assertOk()
            ->assertJsonPath('summary.players', 1)
            ->assertJsonPath('summary.spent_usd', 20)
            ->assertJsonPath('top_players.0.rooms', 2)
            ->assertJsonPath('attempts.total', 0);

        // Rango inválido.
        $this->actingAs($this->makeAdmin())
            ->getJson('/bingo/player-metrics-data?from=2026-12-10&to=2026-12-01')
            ->assertStatus(422);
    }

    /** @test */
    public function guest_is_redirected_when_accessing_bingo_game_endpoints()
    {
        $room = $this->makeRoom();

        $endpoints = [
            ['GET', "/bingo/{$room->hashed_id}/draw-state"],
            ['POST', "/bingo/game-rooms/{$room->hashed_id}/player-buy"],
            ['GET', '/bingo/my-games'],
        ];

        foreach ($endpoints as [$method, $url]) {
            $response = $this->json($method, $url);
            $this->assertContains($response->getStatusCode(), [302, 401], "Endpoint {$method} {$url} debería bloquear a invitados.");
        }
    }

    // ─── Acceso de invitados ────────────────────────────────────────────────────

    /** @test */
    public function guest_is_redirected_when_accessing_bingo_room_management()
    {
        $room = $this->makeRoom();

        $response = $this->getJson('/bingo-rooms/summary-data');
        // Ruta web protegida por 'auth': sin sesión, MultiPermissionMiddleware
        // redirige a login (o el guard 'auth' lo hace antes). Con headers JSON
        // Laravel normalmente devolvería 401, pero aquí el propio middleware
        // de permisos hace el redirect explícito cuando no hay usuario.
        $this->assertContains($response->getStatusCode(), [302, 401]);

        $response = $this->get("/bingo-rooms/{$room->hashed_id}/show");
        $this->assertContains($response->getStatusCode(), [302, 401]);
    }

    /** @test */
    public function identical_player_purchase_within_seconds_is_rejected_as_duplicate()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 100);
        Cache::flush();

        $url = "/bingo/game-rooms/{$room->hashed_id}/player-buy";
        $this->actingAs($player)->postJson($url, ['card_count' => 1])->assertOk();

        $this->actingAs($player)->postJson($url, ['card_count' => 1])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'BINGO_CARD_DUPLICATE_PURCHASE');

        $this->assertEquals(90.0, (float) $wallet->fresh()->balance);
        $this->assertEquals(1, BingoCard::where('room_id', $room->id)->count());
    }

    /** @test */
    public function lobby_visits_feed_the_funnel_and_conversion_is_measured_against_purchases()
    {
        $buyer = $this->makePlayer();
        $browser = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeWallet($buyer, 100);

        $this->actingAs($buyer)->get("/bingo/{$room->hashed_id}/lobby?src=code");
        $this->actingAs($buyer)->get("/bingo/{$room->hashed_id}/lobby?src=lobby");
        $this->actingAs($browser)->get("/bingo/{$room->hashed_id}/lobby?src=cualquiera");

        $visit = \App\Domains\Games\Bingo\Models\Room\BingoRoomVisit::where('room_id', $room->id)->where('user_id', $buyer->id)->first();
        $this->assertSame('code', $visit->source, 'el origen es el de la primera visita');
        $this->assertSame(2, (int) $visit->visits_count);
        $this->assertSame('direct', \App\Domains\Games\Bingo\Models\Room\BingoRoomVisit::where('user_id', $browser->id)->value('source'));

        $this->actingAs($buyer)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertOk();

        $this->actingAs($this->makeAdmin())
            ->getJson("/bingo-rooms/{$room->hashed_id}/funnel")
            ->assertOk()
            ->assertJsonPath('funnel.visitors', 2)
            ->assertJsonPath('funnel.buyers', 1)
            ->assertJsonPath('funnel.not_bought', 1)
            ->assertJsonPath('funnel.conversion_pct', 50)
            ->assertJsonPath('funnel.by_source.0.visitors', 1);
    }

    // ─── Verificar ganador (por sala, no por cartón) ───────────────────────────

    /** @test */
    public function player_can_check_bingo_for_their_room()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeRoomUser($room, $player, 1);

        $response = $this->actingAs($player)
            ->postJson("/bingo/{$room->hashed_id}/check-bingo");

        $response->assertOk()
            ->assertJsonStructure(['success', 'hasBingo']);
    }

    /** @test */
    public function player_can_filter_history_by_search_term()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeRoomUser($room, $player, 1);

        $response = $this->actingAs($player)
            ->get('/bingo/my-games?search=' . $room->uuid_code);

        $response->assertOk();
    }

    // ─── Cartones propios ───────────────────────────────────────────────────────

    /** @test */
    public function player_can_get_their_cards_for_a_room()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $roomUser = $this->makeRoomUser($room, $player, 3);

        for ($i = 0; $i < 3; $i++) {
            $this->makeCard($room, $roomUser, $player);
        }

        $response = $this->actingAs($player)
            ->getJson("/bingo/{$room->hashed_id}/user-cards");

        $response->assertOk()
            ->assertJson(['success' => true])
            ->assertJsonCount(3, 'data');
    }

    // ─── Historial de partidas ──────────────────────────────────────────────────

    /** @test */
    public function player_can_get_their_game_history()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeRoomUser($room, $player, 2);

        $response = $this->actingAs($player)->get('/bingo/my-games');

        $response->assertOk();
    }

    // ─── Compra de cartones (player) ───────────────────────────────────────────

    /** @test */
    public function a_purchase_already_charged_is_not_turned_into_an_error_when_realtime_is_down()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 100);
        Cache::flush();

        // Solo fallan los avisos de Bingo; el resto del sistema (notificaciones de billetera) emite con normalidad.
        $this->app->instance(\Illuminate\Contracts\Broadcasting\Factory::class, new class($this->app) extends \Illuminate\Broadcasting\BroadcastManager {
            public function event($event = null)
            {
                if (is_object($event) && str_starts_with($event::class, 'App\\Domains\\Games\\Bingo\\Events\\')) {
                    throw new \RuntimeException('Reverb caído');
                }

                return parent::event($event);
            }
        });

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertOk();

        $this->assertEquals(90.0, (float) $wallet->fresh()->balance);
        $this->assertEquals(1, BingoCard::where('room_id', $room->id)->count());
    }

    /** @test */
    public function player_can_purchase_bingo_cards()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 100);

        $response = $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", [
                'card_count' => 2,
            ]);

        // 2 cartones * 10.00 USD (card_price_usd) = 20.00 debitados de la wallet.
        // assertEquals (no assertJsonPath) porque PHP serializa floats "redondos"
        // sin decimales por defecto (json_encode(80.0) === "80", no "80.0") --
        // assertJsonPath compara tipo estricto y fallaría contra el int decodificado.
        $response->assertOk();
        $this->assertEquals(80.0, (float) $response->json('wallet_balance'));
        $this->assertEquals(80.0, (float) $wallet->fresh()->balance);
        $this->assertEquals(2, BingoCard::where('room_id', $room->id)->where('creator_user_id', $player->id)->count());
    }

    /**
     * Venta cerrada en cuanto la sala inicia: antes la compra con billetera
     * admitía IN_PROGRESS y el cartón jugaba con fichas ya cantadas.
     *
     * @test
     */
    public function player_cannot_purchase_cards_when_room_is_in_progress()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom(['status_code' => 'IN_PROGRESS']);
        $wallet = $this->makeWallet($player, 100);

        $response = $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1]);

        $response->assertStatus(409)
            ->assertJsonPath('error_code', 'BINGO_CARD_SALES_CLOSED_ROOM_STARTED');
        $this->assertEquals(100.0, (float) $wallet->fresh()->balance);
        $this->assertSame(0, BingoCard::where('room_id', $room->id)->count());
    }

    /**
     * Sala aún ACTIVE pero con la hora de inicio (unix_date) ya pasada — el
     * cron todavía no la pasó a IN_PROGRESS: también está cerrada.
     *
     * @test
     */
    public function player_cannot_purchase_cards_when_room_start_time_has_passed()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['unix_date' => now()->subMinute()->timestamp]);
        $wallet = $this->makeWallet($player, 100);

        $response = $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1]);

        $response->assertStatus(409)
            ->assertJsonPath('error_code', 'BINGO_CARD_SALES_CLOSED_ROOM_STARTED');
        $this->assertEquals(100.0, (float) $wallet->fresh()->balance);
        $this->assertSame(0, BingoCard::where('room_id', $room->id)->count());
    }

    /** @test */
    public function player_cannot_purchase_cards_with_insufficient_balance()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['card_price_usd' => 100.00]);
        $this->makeWallet($player, 50);

        $response = $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", [
                'card_count' => 1,
            ]);

        // playerBuyFromGameRooms() lanza BingoCardGenerateException::insufficientBalance(),
        // que declara su propio status 422 (ver bootstrap/app.php rama 1 —
        // DomainException custom usa httpStatus()/errorCode() propios, nunca
        // un fallback centralizado). BINGO_CARD_INSUFFICIENT_BALANCE ahora es
        // un error-code traducible (antes mensaje humano directo en español
        // hardcodeado) — .env.testing fija APP_LOCALE=en, así que el mensaje
        // real ahora sale en inglés vía lang/en/errors.php (placeholders
        // :balance/:required), no en español.
        $response->assertStatus(422);
        $this->assertStringContainsString('Insufficient wallet balance', $response->json('message') ?? '');
    }

    /** @test */
    public function player_chooses_which_accepted_wallet_pays_and_the_price_follows_it()
    {
        $player = $this->makePlayer();
        $usdWallet = $this->makeWallet($player, 500);
        $ves = $this->secondCurrency('VES', 40);
        $vesWallet = Wallet::factory()->create([
            'user_id' => $player->id, 'currency_id' => $ves->id,
            'balance' => 1000, 'bonus_balance' => 0, 'status' => 'ACTIVE',
        ]);
        $room = $this->makeRoom([], ['allowed_currencies' => json_encode([$this->currency->id, $ves->id])]);

        $price = $this->actingAs($player)->getJson("/bingo/game-rooms/{$room->hashed_id}/player-card-price?currency_id={$ves->id}")
            ->assertOk()
            ->assertJsonPath('currency_id', (string) $ves->id)
            ->assertJsonCount(2, 'wallet_options')
            ->json();
        $this->assertEquals(400.0, (float) $price['card_price'], '10 USD × 40');

        $this->actingAs($player)->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2, 'currency_id' => (string) $ves->id])
            ->assertOk();
        $this->assertEquals(200.0, (float) $vesWallet->fresh()->balance);
        $this->assertEquals(500.0, (float) $usdWallet->fresh()->balance);
    }

    /** @test */
    public function player_pays_with_a_wallet_in_a_currency_the_room_accepts()
    {
        // Bolívares con más saldo NOMINAL que los dólares: antes la compra
        // tomaba esa billetera aunque la sala solo aceptara USD.
        $player = $this->makePlayer();
        $usdWallet = $this->makeWallet($player, 50);
        $ves = $this->secondCurrency('VES', 40);
        $vesWallet = Wallet::factory()->create([
            'user_id' => $player->id, 'currency_id' => $ves->id,
            'balance' => 100000, 'bonus_balance' => 0, 'status' => 'ACTIVE',
        ]);
        $room = $this->makeRoom(); // allowed_currencies = [USD], 10 USD el cartón

        $this->actingAs($player)->getJson("/bingo/game-rooms/{$room->hashed_id}/player-card-price")
            ->assertOk()
            ->assertJsonPath('currency_id', (string) $this->currency->id)
            ->assertJsonCount(1, 'wallet_options');

        $this->actingAs($player)->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertOk();
        $this->assertEquals(40.0, (float) $usdWallet->fresh()->balance);
        $this->assertEquals(100000.0, (float) $vesWallet->fresh()->balance, 'La billetera en una moneda no aceptada no se toca');

        // Elegir explícitamente una moneda que la sala no acepta: rechazado.
        $this->actingAs($player)->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1, 'currency_id' => (string) $ves->id])
            ->assertStatus(422);
        $this->assertEquals(100000.0, (float) $vesWallet->fresh()->balance);
    }

    /** @test */
    public function player_price_info_exposes_special_card_price()
    {
        config(['bingo.special_card_surcharge_pct' => 25]);
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['allow_special_card' => true, 'max_special_cards' => 3]);
        $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->getJson("/bingo/game-rooms/{$room->hashed_id}/player-card-price")
            ->assertOk()
            ->assertJsonPath('allow_special_card', true)
            ->assertJsonPath('max_special_cards', 3)
            ->assertJsonPath('special_card_price', 12.5);
    }

    /** @test */
    public function player_purchase_accumulates_ltv_stats_and_reversal_subtracts_them()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2])
            ->assertOk();

        $ru = BingoRoomUser::where('room_id', $room->id)->where('user_id', $player->id)->first();
        $this->assertEquals(20.0, (float) $ru->amount_spent_usd);
        $this->assertNotNull($ru->first_purchase_at);
        $this->assertNotNull($ru->last_purchase_at);
        $this->assertNotNull($player->fresh()->first_purchase_at);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertOk();
        $this->assertEquals(30.0, (float) $ru->fresh()->amount_spent_usd);

        // Reembolso del primer lote: baja el gasto acumulado.
        $lot = \App\Domains\Games\Bingo\Models\Card\BingoCardLot::where('room_id', $room->id)->orderBy('created_at')->orderBy('id')->first();
        app(\App\Domains\Games\Bingo\Services\Room\Metrics\BingoLotSaleReversalService::class)->reverse($lot, $room);
        $this->assertEquals(30.0 - round((float) $lot->sale_amount / (float) $lot->exchange_rate, 3), (float) $ru->fresh()->amount_spent_usd);
    }

    /** @test */
    public function player_purchase_is_rejected_when_expected_price_differs()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", [
                'card_count' => 1,
                'expected_card_price' => 7.00,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'BINGO_CARD_PRICE_CHANGED');

        $this->assertEquals(100.0, (float) $wallet->fresh()->balance);

        // Con el precio vigente la compra procede.
        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", [
                'card_count' => 1,
                'expected_card_price' => 10.00,
            ])
            ->assertOk();
        $this->assertEquals(90.0, (float) $wallet->fresh()->balance);
    }

    /** @test */
    public function player_special_cards_are_charged_with_surcharge_and_flagged()
    {
        config(['bingo.special_card_surcharge_pct' => 25]);
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['allow_special_card' => true, 'max_special_cards' => 2]);
        $wallet = $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 3, 'special_count' => 2])
            ->assertOk();

        // 1 normal (10) + 2 especiales (12.50 c/u) = 35.
        $this->assertEquals(65.0, (float) $wallet->fresh()->balance);
        $this->assertEquals(2, BingoCard::where('room_id', $room->id)->where('is_special', true)->count());
        $this->assertEquals(3, BingoCard::where('room_id', $room->id)->count());

        // El lote guarda el importe realmente cobrado (base del reembolso).
        $lot = \App\Domains\Games\Bingo\Models\Card\BingoCardLot::where('room_id', $room->id)->first();
        $this->assertEquals(35.0, (float) $lot->sale_amount);
        // Detalle por lote para métricas.
        $this->assertSame(2, (int) $lot->special_count);
        $this->assertEquals(5.0, (float) $lot->special_surcharge_amount);
        $this->assertSame(0, (int) $lot->custom_count);
        $this->assertEquals(0.0, (float) $lot->custom_surcharge_amount);
    }

    /** @test */
    public function player_special_cards_respect_room_rules()
    {
        $player = $this->makePlayer();
        $this->makeWallet($player, 500);

        $closed = $this->makeRoom();
        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$closed->hashed_id}/player-buy", ['card_count' => 1, 'special_count' => 1])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'BINGO_CARD_SPECIAL_NOT_ALLOWED');

        $room = $this->makeRoom([], ['allow_special_card' => true, 'max_special_cards' => 2]);
        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1, 'special_count' => 2])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BINGO_CARD_SPECIAL_EXCEED_COUNT');

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 3, 'special_count' => 3])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BINGO_CARD_SPECIAL_EXCEED_LIMIT');

        // El tope es por jugador y sala: 2 ya comprados + 1 más no entra.
        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2, 'special_count' => 2])
            ->assertOk();
        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2, 'special_count' => 1])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BINGO_CARD_SPECIAL_EXCEED_LIMIT');
    }

    /** @test */
    public function player_spending_limits_and_self_exclusion_block_purchases_and_feed_metrics()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeWallet($player, 500);
        $buy = fn (int $n) => $this->actingAs($player)->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => $n]);

        // Primer límite: rige de inmediato.
        $this->actingAs($player)->putJson('/bingo/responsible-gaming/limits', ['daily' => 25])
            ->assertOk()->assertJsonPath('limits.daily', 25)->assertJsonPath('pending', null);

        $buy(2)->assertOk();
        $this->actingAs($player)->getJson('/bingo/responsible-gaming/data')
            ->assertOk()->assertJsonPath('spent.daily', 20);

        // 20 + 10 supera el límite de 25 → se rechaza y queda como venta perdida.
        $buy(1)->assertStatus(422)->assertJsonPath('error_code', 'BINGO_SPENDING_LIMIT_EXCEEDED');
        $this->assertSame(1, \App\Domains\Games\Bingo\Models\Card\BingoPurchaseAttempt::where('error_code', 'BINGO_SPENDING_LIMIT_EXCEEDED')->count());

        // Subir el límite espera el enfriamiento (sigue bloqueado); bajarlo rige ya.
        $this->actingAs($player)->putJson('/bingo/responsible-gaming/limits', ['daily' => 100])
            ->assertOk()->assertJsonPath('limits.daily', 25)->assertJsonPath('pending.daily', 100);
        $buy(1)->assertStatus(422);
        $this->actingAs($player)->putJson('/bingo/responsible-gaming/limits', ['daily' => 15])
            ->assertOk()->assertJsonPath('limits.daily', 15)->assertJsonPath('pending', null);

        // Autoexclusión: bloquea y no se puede acortar.
        $this->actingAs($player)->postJson('/bingo/responsible-gaming/self-exclude', ['days' => 30])->assertOk();
        $this->actingAs($player)->postJson('/bingo/responsible-gaming/self-exclude', ['days' => 1])->assertOk();
        $until = \App\Models\PlayerGamingLimit::where('user_id', $player->id)->value('self_excluded_until');
        $this->assertTrue(\Illuminate\Support\Carbon::parse($until)->greaterThan(now()->addDays(29)));
        $buy(1)->assertStatus(403)->assertJsonPath('error_code', 'BINGO_SELF_EXCLUDED');
        $this->actingAs($player)->postJson('/bingo/responsible-gaming/self-exclude', ['days' => 5])->assertStatus(422);

        // Métricas globales.
        $this->actingAs($this->makeAdmin())->getJson('/bingo/player-metrics-data')
            ->assertOk()
            ->assertJsonPath('responsible_gaming.players_with_limits', 1)
            ->assertJsonPath('responsible_gaming.with_daily', 1)
            ->assertJsonPath('responsible_gaming.self_excluded_now', 1)
            ->assertJsonPath('responsible_gaming.blocked_by_limit', 2)
            ->assertJsonPath('responsible_gaming.blocked_by_exclusion', 1);
    }

    // ─── Sorteo / números cantados ──────────────────────────────────────────────

    /** @test */
    public function player_with_cards_can_get_current_draw_state()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeRoomUser($room, $player, 1);

        $response = $this->actingAs($player)
            ->getJson("/bingo/{$room->hashed_id}/draw-state");

        // BingoGameService::getDrawState() devuelve la clave 'draw' (no 'drawnNumbers')
        // con las fichas cantadas, junto a totalPlayers/prizePool/roomFinished/etc.
        $response->assertOk()
            ->assertJsonStructure(['draw', 'totalPlayers', 'prizePool', 'roomFinished']);
    }

    /** @test */
    public function player_without_a_wallet_in_an_accepted_currency_cannot_buy()
    {
        $player = $this->makePlayer();
        $ves = $this->secondCurrency('VES', 40);
        Wallet::factory()->create([
            'user_id' => $player->id, 'currency_id' => $ves->id,
            'balance' => 100000, 'bonus_balance' => 0, 'status' => 'ACTIVE',
        ]);
        $room = $this->makeRoom();

        $this->actingAs($player)->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
            ->assertStatus(422)
            ->assertJsonPath('message', __('errors.BINGO_CARD_CURRENCY_NOT_ALLOWED'));
        $this->assertSame(0, BingoCard::where('room_id', $room->id)->count());
    }

    /** @test */
    public function player_without_cards_cannot_access_draw_state()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        // El jugador NO compró cartones en esta sala -> BingoRoomPolicy::viewGame deniega.

        $response = $this->actingAs($player)
            ->getJson("/bingo/{$room->hashed_id}/draw-state");

        $response->assertStatus(403);
    }

    /** @test */
    public function pos_sales_are_rate_limited_per_user_and_room()
    {
        $user = $this->makePlayer();
        $room = $this->makeRoom();
        $url = "/bingo-card/{$room->hashed_id}/generate";

        // Cuerpo vacío: la petición se rechaza igual (validación o permisos), pero el límite cuenta cada una.
        for ($i = 0; $i < 60; $i++) {
            $this->assertNotSame(429, $this->actingAs($user)->postJson($url, [])->getStatusCode());
        }

        $this->actingAs($user)->postJson($url, [])->assertStatus(429);
    }

    /** @test */
    public function purchase_quantity_must_be_between_1_and_40()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeWallet($player, 1000);

        // El controlador valida card_count inline (no vía FormRequest) y el Handler
        // global reescribe TODAS las respuestas AJAX/JSON -- incluida ValidationException --
        // a {success:false, message:"..."}, perdiendo la clave estándar 'errors' que usa
        // assertJsonValidationErrors(). Se verifica el mensaje de validación en su lugar.
        $response = $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", [
                'card_count' => 0,
            ]);

        $response->assertStatus(422);
        // Laravel humaniza el nombre del atributo en el mensaje: "card_count" -> "card count".
        $this->assertStringContainsString('card count', $response->json('message') ?? '');

        $response = $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", [
                'card_count' => 41,
            ]);

        $response->assertStatus(422);
        // Laravel humaniza el nombre del atributo en el mensaje: "card_count" -> "card count".
        $this->assertStringContainsString('card count', $response->json('message') ?? '');
    }

    /** @test */
    public function purchases_store_channel_and_ip_and_flag_shared_ips()
    {
        $room = $this->makeRoom();
        $players = [$this->makePlayer(), $this->makePlayer(), $this->makePlayer()];

        foreach ($players as $i => $p) {
            $this->makeWallet($p, 100);
            $headers = $i === 0 ? ['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Mobile'] : ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64)'];
            $this->actingAs($p)
                ->withHeaders($headers)
                ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
                ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 1])
                ->assertOk();
        }

        $lots = \App\Domains\Games\Bingo\Models\Card\BingoCardLot::where('room_id', $room->id)->get();
        $this->assertEqualsCanonicalizing(['mobile', 'web', 'web'], $lots->pluck('channel')->all());
        $this->assertSame('203.0.113.7', $lots->first()->purchase_ip);

        $res = $this->actingAs($this->makeAdmin())
            ->getJson("/bingo-rooms/{$room->hashed_id}/funnel")
            ->assertOk()
            ->assertJsonPath('channels.shared_ips', 1);
        $this->assertSame(['mobile', 'web'], collect($res->json('channels.by_channel'))->pluck('channel')->sort()->values()->all());
        // Por sala no se entrega el detalle de IPs.
        $this->assertSame([], $res->json('channels.shared_ip_detail'));

        // El reporte global sí lo muestra, enmascarado.
        $this->actingAs($this->makeAdmin())
            ->getJson('/bingo/player-metrics-data')
            ->assertOk()
            ->assertJsonPath('channels.shared_ip_detail.0.ip', '203.0.113.x')
            ->assertJsonPath('channels.shared_ip_detail.0.users', 3);
    }

    /** @test */
    public function rejected_purchases_are_recorded_as_attempts_without_changing_the_error()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeWallet($player, 5);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 3])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BINGO_CARD_INSUFFICIENT_BALANCE');

        $attempt = \App\Domains\Games\Bingo\Models\Card\BingoPurchaseAttempt::where('room_id', $room->id)->first();
        $this->assertNotNull($attempt);
        $this->assertSame('BINGO_CARD_INSUFFICIENT_BALANCE', $attempt->error_code);
        $this->assertSame(3, (int) $attempt->card_count);
        $this->assertEquals(30.0, (float) $attempt->required_amount);
        $this->assertEquals(5.0, (float) $attempt->wallet_balance);
        $this->assertEquals(0, BingoCard::where('room_id', $room->id)->count());
    }

    /** @test */
    public function retrying_a_purchase_with_the_same_idempotency_key_returns_the_first_result_without_charging_again()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 100);
        $url = "/bingo/game-rooms/{$room->hashed_id}/player-buy";
        $headers = ['Idempotency-Key' => 'intento-compra-0001'];

        $first = $this->actingAs($player)->postJson($url, ['card_count' => 2], $headers)->assertOk();
        $balanceAfter = (float) $wallet->fresh()->balance;
        $lots = \App\Domains\Games\Bingo\Models\Card\BingoCardLot::where('room_id', $room->id)->count();

        // Pasada la ventana corta de la huella de compra (5 s), el reintento de una respuesta perdida repite la clave.
        $this->travel(10)->seconds();

        $retry = $this->actingAs($player)->postJson($url, ['card_count' => 2], $headers);
        $retry->assertOk();
        $this->assertSame($balanceAfter, (float) $wallet->fresh()->balance, 'No se cobra de nuevo.');
        $this->assertSame($lots, \App\Domains\Games\Bingo\Models\Card\BingoCardLot::where('room_id', $room->id)->count());
        $this->assertSame($first->json('card_count'), $retry->json('card_count'));
    }

    /** @test */
    public function room_players_metrics_report_ltv_and_new_vs_returning()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2])
            ->assertOk();

        $res = $this->actingAs($this->makeAdmin())
            ->getJson("/bingo-rooms/{$room->hashed_id}/players/metrics")
            ->assertOk()
            ->assertJsonPath('summary.players', 1)
            ->assertJsonPath('summary.new_players', 1)
            ->assertJsonPath('summary.returning_players', 0)
            ->assertJsonPath('summary.spent_usd', 20)
            ->assertJsonPath('summary.net_usd', 20)
            ->assertJsonPath('top_players.0.cards', 2)
            ->assertJsonPath('top_players.0.username', $player->username);

        // Nunca se expone contacto del jugador.
        $this->assertArrayNotHasKey('email', $res->json('top_players.0'));
        $this->assertArrayNotHasKey('phone_number', $res->json('top_players.0'));
    }

    /** @test */
    public function room_purchase_attempts_group_by_reason_and_count_recovered_players()
    {
        $player = $this->makePlayer();
        $room = $this->makeRoom();
        $wallet = $this->makeWallet($player, 5);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2])
            ->assertStatus(422);

        // Recarga y compra: queda como jugador recuperado.
        $wallet->update(['balance' => 100]);
        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2])
            ->assertOk();

        $this->actingAs($this->makeAdmin())
            ->getJson("/bingo-rooms/{$room->hashed_id}/purchase-attempts")
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('users', 1)
            ->assertJsonPath('recovered_users', 1)
            ->assertJsonPath('by_code.0.error_code', 'BINGO_CARD_INSUFFICIENT_BALANCE')
            ->assertJsonPath('by_code.0.pct', 100);
    }

    /** @test */
    public function room_stats_snapshot_includes_sales_metrics()
    {
        config(['bingo.special_card_surcharge_pct' => 25]);
        $player = $this->makePlayer();
        $room = $this->makeRoom([], ['allow_special_card' => true, 'max_special_cards' => 2, 'max_cards_to_start' => 10]);
        $this->makeWallet($player, 100);

        $this->actingAs($player)
            ->postJson("/bingo/game-rooms/{$room->hashed_id}/player-buy", ['card_count' => 2, 'special_count' => 1])
            ->assertOk();

        $stat = app(\App\Domains\Games\Bingo\Services\Room\BingoRoomStatsAggregator::class)->aggregate($room->fresh());

        $this->assertSame(10, (int) $stat->capacity_cards);
        $this->assertEquals(20.0, (float) $stat->occupancy_pct);
        $this->assertSame(1, (int) $stat->buyers);
        $this->assertSame(1, (int) $stat->new_players);
        $this->assertSame(0, (int) $stat->returning_players);
        $this->assertEquals(22.5, (float) $stat->avg_ticket_usd);
        $this->assertEquals(2.5, (float) $stat->surcharge_usd);
        $this->assertEquals(0.0, (float) $stat->refunded_usd);

        // El endpoint existente /stats lo entrega.
        $this->actingAs($this->makeAdmin())
            ->getJson("/bingo-rooms/{$room->hashed_id}/stats")
            ->assertOk()
            ->assertJsonPath('buyers', 1)
            ->assertJsonPath('capacity_cards', 10);

        // Y el reporte global agrega las salas cerradas del rango.
        $this->actingAs($this->makeAdmin())
            ->getJson('/bingo/player-metrics-data')
            ->assertOk()
            ->assertJsonPath('rooms.rooms', 1)
            ->assertJsonPath('rooms.avg_occupancy_pct', 20)
            ->assertJsonPath('rooms.new_players', 1)
            ->assertJsonPath('rooms.surcharge_usd', 2.5);
    }

    public function test_only_superadmin_can_void_a_started_draw() : void
    {
        $room = $this->makeRoom();

        // Usuario con permiso de gestión de salas pero sin rol superadmin.
        $manager = User::factory()->create(['country_id' => $this->country->id]);
        $manager->givePermissionTo('games.manage');
        $this->actingAs($manager)
            ->postJson("/bingo-rooms/{$room->hashed_id}/void-draw", ['reason' => 'Sorteo trabado tras una caída'])
            ->assertForbidden();

        // Superadmin: llega al servicio, que rechaza porque la sala no inició.
        $this->actingAs($this->makeAdmin())
            ->postJson("/bingo-rooms/{$room->hashed_id}/void-draw", ['reason' => 'Sorteo trabado tras una caída'])
            ->assertStatus(409);

        $this->actingAs($this->makeAdmin())
            ->postJson("/bingo-rooms/{$room->hashed_id}/void-draw", ['reason' => 'corto'])
            ->assertUnprocessable();
    }

    private function makeAdmin() : User
    {
        $admin = User::factory()->create(['country_id' => $this->country->id]);
        $admin->assignRole('superadmin');

        return $admin;
    }

    private function makeCard(BingoRoom $room, BingoRoomUser $roomUser, User $user) : BingoCard
    {
        // card_lot_id es FK NOT NULL a bingo_card_lots -- con FOREIGN_KEY_CHECKS=0
        // (activo en setUp) no se requiere una fila real, igual que el resto de
        // los FKs sintéticos usados en makeRoom().
        return BingoCard::create([
            'id' => BingoCard::generateSnowflakeId(),
            'room_id' => $room->id,
            'creator_user_id' => $user->id,
            'room_user_id' => $roomUser->id,
            'card_lot_id' => $this->nextId(),
            'currency_id' => $this->currency->id,
            'serial_number' => 'BINGO-' . strtoupper(substr((string) \Illuminate\Support\Str::uuid(), 0, 8)),
            'card_numbers' => json_encode(['B' => [1, 2, 3, 4, 5]]),
            'card_hash' => hash('sha256', uniqid('', true)),
            'status' => BingoCard::STATUS_ACTIVE,
            'is_validated' => false,
            'is_custom_card' => false,
        ]);
    }

    private function makePlayer() : User
    {
        $player = User::factory()->create(['country_id' => $this->country->id]);
        $player->assignRole('player');
        $player->givePermissionTo('games.bingo');

        return $player;
    }

    private function makeRoom(array $roomOverrides = [], array $configOverrides = []) : BingoRoom
    {
        $roomId = $this->nextId();
        $statusCode = $roomOverrides['status_code'] ?? 'ACTIVE';
        unset($roomOverrides['status_code']);

        $roomDefaults = [
            'id' => $roomId,
            'uuid_code' => (string) \Illuminate\Support\Str::uuid(),
            'status_id' => GameStatus::codeToId($statusCode),
            'creator_user_id' => $this->user->id,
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
        ];

        DB::table('bingo_rooms')->insert(array_merge($roomDefaults, $roomOverrides));

        $configDefaults = [
            'id' => $this->nextId(),
            'room_id' => $roomId,
            'template_id' => null,
            'parent_automatic_id' => null,
            'is_scheduled' => 'N',
            'from_house' => 'N',
            // Tipo real PUBLIC: canPlayerAccessRoom() cierra los tipos
            // desconocidos, así que un ID sintético sin fila bloquearía la compra.
            'room_type_id' => $this->publicRoomTypeId(),
            'creator_user_id' => $this->user->id,
            'connection_type_id' => $this->nextId(),
            'in_live' => 'N',
            // unix_date en el futuro (no "ahora"): BingoRoomService::summaryData()
            // llama CheckExpiredBingoRoomsService::handle() en cada listado, que
            // mueve a INACTIVE/IN_PROGRESS cualquier sala ACTIVE cuyo unix_date ya
            // sea <= now(). Con "ahora" exacto, la sala podía expirar entre su
            // creación y el request del test, dejándola fuera del filtro ?status=ACTIVE.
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
        ];

        DB::table('bingo_rooms_config')->insert(array_merge($configDefaults, $configOverrides));

        return BingoRoom::find($roomId);
    }

    private function makeRoomUser(BingoRoom $room, User $user, int $cardsPurchased = 1) : BingoRoomUser
    {
        return BingoRoomUser::create([
            'room_id' => $room->id,
            'user_id' => $user->id,
            'role' => BingoRoomUser::ROLE_PLAYER,
            'cards_purchased' => $cardsPurchased,
            'winner' => 'N',
        ]);
    }

    private function makeWallet(User $user, float $balance = 1000) : Wallet
    {
        return Wallet::factory()->create([
            'user_id' => $user->id,
            'currency_id' => $this->currency->id,
            'balance' => $balance,
            'bonus_balance' => 0,
            'status' => 'ACTIVE',
        ]);
    }

    private function nextId() : string
    {
        return (string) (200000000000000000 + (++self::$idCounter));
    }

    /**
     * Crea una sala de bingo + su config directamente vía DB (bypasea el boot
     * de SnowflakeId, igual que GenerateBingoRoomsCommandTest). Los FKs a
     * room_types/connection_types/prize_pool_types usan IDs sintéticos: con
     * FOREIGN_KEY_CHECKS=0 no requieren fila real, igual que en el resto de
     * la suite de Bingo ya migrada.
     */
    private function publicRoomTypeId() : string
    {
        return $this->roomTypeId('PUBLIC');
    }

    private function roomTypeId(string $code) : string
    {
        $id = DB::table('room_types')->where('code', $code)->value('id');
        if ($id === null) {
            $id = $this->nextId();
            DB::table('room_types')->insert([
                'id' => $id, 'code' => $code, 'label' => $code, 'status' => 'ACTIVE',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return (string) $id;
    }

    private function secondCurrency(string $iso, float $rate) : Currency
    {
        $currency = Currency::firstOrCreate(
            ['iso_code' => $iso],
            ['symbol' => $iso, 'name' => $iso, 'type' => 'FIAT', 'decimal_places' => 2, 'status' => 'ACTIVE'],
        );
        DB::table('exchange_rates')->insert([
            'id' => $this->nextId(), 'user_id' => $this->user->id, 'currency_id' => $currency->id,
            'amount' => $rate, 'percentage' => 0, 'status' => 'ACTIVE', 'source' => 'user',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $currency;
    }

    private function seedGameStatuses() : void
    {
        // GameStatus::codeToId() cachea el mapa code->id 60s (Cache::tags),
        // pero este test usa DatabaseTransactions: la transacción SQL se
        // revierte al terminar cada test, mientras la cache de aplicación
        // NO se revierte con ella. Sin este forgetCache(), un ID cacheado por
        // un test anterior en la misma corrida puede apuntar a una fila que
        // ya no existe en la transacción actual (o que fue recreada con otro
        // Snowflake id), causando que los filtros por status no encuentren
        // nada (0 resultados esperando 1).
        GameStatus::forgetCache();

        $statuses = ['ACTIVE', 'INACTIVE', 'DELETED', 'CLOSED', 'IN_PROGRESS', 'FINISHED', 'REFUND', 'OFFLINE'];
        foreach ($statuses as $code) {
            if (! GameStatus::where('code', $code)->exists()) {
                GameStatus::create(['code' => $code, 'label' => $code]);
            }
        }
    }

    private function seedRolesAndPermissions() : void
    {
        // roles.id es Snowflake (no autoincrement) y roles.prefix es NOT NULL/unique
        // -- Spatie\Role no conoce el trait SnowflakeId, por lo que hay que asignar
        // ambos campos a mano (mismo patrón que RoleSeeder::run()).
        foreach (['superadmin', 'player'] as $name) {
            if (! Role::where('name', $name)->where('guard_name', 'web')->exists()) {
                // Role::create() no acepta 'id' (Spatie\Role guarda su propia PK en el
                // constructor: $this->guarded[] = $this->primaryKey;) -- hay que asignarlo
                // después de instanciar, igual que RoleSeeder::run().
                $role = new Role([
                    'name' => $name,
                    'guard_name' => 'web',
                    'prefix' => $name,
                    'type' => 'web',
                ]);
                $role->id = $this->nextId();
                $role->save();
            }
        }

        Permission::firstOrCreate(['name' => 'games.bingo', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'games.manage', 'guard_name' => 'web']);
    }
}
