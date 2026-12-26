<?php

namespace Tests\Unit\Domains\Bingo;

use App\Domains\Games\Bingo\Models\Card\BingoCardLot;
use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Models\Room\BingoRoomConfig;
use App\Domains\Games\Bingo\Models\Room\User\BingoRoomUser;
use App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomStateCoordinator;
use App\Domains\Games\Bingo\Services\Room\Metrics\RoomMetricsService;
use App\Domains\Games\Bingo\Services\Room\User\RoomUserRegistrationService;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Games\Common\ConnectionType\ConnectionType;
use App\Models\Games\Common\PrizePool\PrizePoolType;
use App\Models\Games\Common\Room\RoomType;
use App\Models\Games\Common\Utils\GameStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cubre el hallazgo crítico de la auditoría de Bingo (2026-08-31): antes del
 * fix, updateRoomMetricsWithCommissions() calculaba los nuevos totales a
 * partir de los atributos del objeto $room recibido por parámetro, sin
 * releerlos con lockForUpdate(). Dos compras concurrentes en la misma sala
 * -- cada una con su propia instancia de $room cargada ANTES de que la otra
 * hiciera commit -- perdían silenciosamente el incremento financiero de una
 * de ellas (lost update): el jugador paga bien (su wallet tiene lock propio
 * en WalletService), pero total_cards/total_sales/prize_pool/comisiones de
 * la sala quedan subestimados.
 *
 * No es un test de concurrencia real (no hay dos procesos/hilos ni dos
 * conexiones DB paralelas) -- reproduce la condición exacta que causaba el
 * bug: dos llamadas al servicio, cada una con una instancia de BingoRoom
 * distinta que aún ve los contadores en su valor ANTERIOR al primer update.
 * Sin el lockForUpdate() + relectura dentro del método, la segunda llamada
 * sobreescribiría con su propio cálculo parcial en vez de sumar sobre lo que
 * la primera ya persistió.
 */
class RoomMetricsServiceConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private int|string $currencyId;

    /** @test */
    public function count_methods_are_read_only_and_do_not_reconcile_room_snapshots()
    {
        $room = $this->makeRoom();
        $roomUser = BingoRoomUser::create([
            'room_id' => $room->id,
            'user_id' => $room->creator_user_id,
            'role' => BingoRoomUser::ROLE_PLAYER,
            'cards_purchased' => 4,
            'automarker' => 1,
        ]);
        BingoCardLot::create([
            'room_id' => $room->id,
            'user_id' => $room->creator_user_id,
            'room_user_id' => $roomUser->id,
            'currency_id' => $this->currencyId,
            'card_count' => 4,
            'card_price' => 10,
            'exchange_rate' => 1,
            'sale_amount' => 40,
            'status' => 'ACTIVE',
        ]);

        $room->forceFill(['total_players' => 77, 'total_cards' => 99])->save();
        $coordinator = app(BingoRoomStateCoordinator::class);

        $this->assertSame(1, $coordinator->countPlayers((string) $room->id));
        $this->assertSame(4, $coordinator->countCards((string) $room->id));
        $this->assertSame(1, $coordinator->countPlayersForCapacity((string) $room->id));

        $fresh = $room->fresh();
        $this->assertSame(77, (int) $fresh->total_players, 'Un count no debe escribir total_players.');
        $this->assertSame(99, (int) $fresh->total_cards, 'Un count no debe escribir total_cards.');
    }

    /** @test */
    public function pos_seller_role_is_not_counted_as_player_and_promotes_when_the_seller_plays()
    {
        $room = $this->makeRoom();
        $service = app(RoomUserRegistrationService::class);
        $userData = [
            'roomId' => (string) $room->id,
            'creator' => ['id' => (string) $room->creator_user_id],
            'cardCount' => 1,
            'externalPlayerId' => 'external-buyer-1',
        ];

        $result = $service->registerOrUpdateRoomUser($userData);
        $this->assertNotNull($result);
        $roomUser = BingoRoomUser::findOrFail($result['id']);
        $this->assertSame(BingoRoomUser::ROLE_SELLER, $roomUser->role);

        unset($userData['externalPlayerId']);
        $userData['roomUser'] = (string) $roomUser->id;
        $service->registerOrUpdateRoomUser($userData);

        $this->assertSame(BingoRoomUser::ROLE_PLAYER_SELLER, $roomUser->fresh()->role);
    }

    /** @test */
    public function two_concurrent_purchases_do_not_lose_either_increment()
    {
        $room = $this->makeRoom();
        $service = app(RoomMetricsService::class);

        // Dos instancias independientes de la MISMA fila, cargadas ANTES de que
        // cualquiera de las dos compras haga su update -- exactamente lo que
        // ocurriría con dos requests HTTP concurrentes, cada uno resolviendo su
        // propio $room al inicio de BingoCardGenerationService::generateCards().
        $roomSnapshotA = BingoRoom::find($room->id);
        $roomSnapshotB = BingoRoom::find($room->id);

        $saleDataA = ['cardCount' => 2, 'currency' => $this->currencyId, 'exchangeRate' => 1];
        $saleDataB = ['cardCount' => 3, 'currency' => $this->currencyId, 'exchangeRate' => 1];

        // Compra A: 2 cartones x $10 = $20
        $resultA = $service->updateRoomMetricsWithCommissions($roomSnapshotA, $saleDataA, 20.0);
        $this->assertTrue($resultA);

        // Compra B: 3 cartones x $10 = $30 -- su $roomSnapshotB todavía tiene
        // total_cards=0/total_sales=0 en memoria, igual que antes de la compra A.
        $resultB = $service->updateRoomMetricsWithCommissions($roomSnapshotB, $saleDataB, 30.0);
        $this->assertTrue($resultB);

        // La venta financiera acumula correctamente, pero total_cards no se
        // modifica por delta: solo se reconstruye después de persistir el lote.
        $roomUser = BingoRoomUser::create([
            'room_id' => $room->id,
            'user_id' => $room->creator_user_id,
            'role' => BingoRoomUser::ROLE_PLAYER,
            'cards_purchased' => 5,
            'automarker' => 1,
        ]);
        BingoCardLot::create([
            'room_id' => $room->id,
            'user_id' => $room->creator_user_id,
            'room_user_id' => $roomUser->id,
            'currency_id' => $this->currencyId,
            'card_count' => 5,
            'card_price' => 10,
            'exchange_rate' => 1,
            'sale_amount' => 50,
            'status' => 'ACTIVE',
        ]);

        $coordinator = app(BingoRoomStateCoordinator::class);
        $counts = $coordinator->synchronizeCounters((string) $room->id);
        $again = $coordinator->synchronizeCounters((string) $room->id);
        $fresh = $room->fresh();

        $this->assertSame(5, $counts['total_cards']);
        $this->assertSame(1, $counts['total_players']);
        $this->assertSame($counts, $again, 'La sincronización debe ser idempotente.');
        $this->assertSame(5, (int) $fresh->total_cards);
        $this->assertSame(1, (int) $fresh->total_players);
        $this->assertEquals(50.0, (float) $fresh->total_sales, 'total_sales debe acumular ambas ventas.');

        // rke_commission (5%) y room_commission (10%) también deben acumularse
        // sobre el total real ($50), no solo sobre la última venta procesada ($30).
        $this->assertEqualsWithDelta(2.5, (float) $fresh->rke_commission, 0.01, 'rke_commission debe acumular ambas ventas.');
        $this->assertEqualsWithDelta(5.0, (float) $fresh->room_commission, 0.01, 'room_commission debe acumular ambas ventas.');
    }

    /** @test */
    public function update_all_metrics_rolls_back_prior_increments_when_a_later_metric_fails()
    {
        $room = $this->makeRoom();
        $service = new class extends RoomMetricsService
        {
            public function updateTotalSales(BingoRoom $room, float $saleAmount) : bool
            {
                return false;
            }
        };

        $result = $service->updateAllMetrics($room, [
            'cardCount' => 2,
            'saleAmount' => 20.0,
        ]);

        $this->assertFalse($result);
        $this->assertSame(0, (int) $room->fresh()->total_cards);
        $this->assertSame(0.0, (float) $room->fresh()->total_sales);
    }

    private function makeRoom() : BingoRoom
    {
        $country = Country::firstOrCreate(
            ['iso_code_2' => 'TC'],
            ['name' => 'Test Country', 'iso_code_3' => 'TCO'],
        );

        $user = User::factory()->create(['country_id' => $country->id]);

        $status = GameStatus::firstOrCreate(['code' => 'ACTIVE'], ['label' => 'Activa']);
        $roomType = RoomType::firstOrCreate(['code' => 'PUBLIC'], ['label' => 'Pública']);
        $connectionType = ConnectionType::firstOrCreate(['code' => 'ONLINE'], ['label' => 'Online']);
        // El tipo de bote no altera el reparto de la venta (ver RoomMetricsService:
        // todos los tipos, incluido PRIZE, acumulan comisiones y bote).
        // game_id es NOT NULL (prize_pool_types es per-game, ver PrizePoolTypeSeeder) —
        // sin este Game::firstOrCreate() previo, el insert falla con
        // "Field 'game_id' doesn't have a default value".
        $game = \App\Models\Game::firstOrCreate(['name' => 'BINGO'], ['status' => 'ACTIVE']);
        $prizePoolType = PrizePoolType::firstOrCreate(
            ['game_id' => $game->id, 'code' => 'STANDARD'],
            ['label' => 'Estándar', 'is_accumulative' => false],
        );
        $currency = Currency::firstOrCreate(['iso_code' => 'USD'], ['name' => 'Dollar', 'type' => 'FIAT']);

        $room = BingoRoom::create([
            'uuid_code' => (string) Str::uuid(),
            'status_id' => $status->id,
            'creator_user_id' => $user->id,
            'total_cards' => 0,
            'total_sales' => 0,
            'prize_pool' => 0,
            'rke_commission' => 0,
            'room_commission' => 0,
        ]);

        BingoRoomConfig::create([
            'room_id' => $room->id,
            'room_type_id' => $roomType->id,
            'creator_user_id' => $user->id,
            'connection_type_id' => $connectionType->id,
            'prize_pool_type_id' => $prizePoolType->id,
            'rke_commission' => 5,
            'room_commission' => 10,
        ]);

        $this->currencyId = $currency->id;

        return $room;
    }
}
