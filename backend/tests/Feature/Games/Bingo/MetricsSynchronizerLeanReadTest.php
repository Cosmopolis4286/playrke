<?php

declare(strict_types=1);

namespace Tests\Feature\Games\Bingo;

use App\Domains\Games\Bingo\Models\Room\BingoRoom;
use App\Domains\Games\Bingo\Services\Room\Metrics\BingoRoomMetricsSynchronizer;
use App\Models\Games\Common\Utils\GameStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** synchronize() lee solo los campos del desglose que usa; el resultado debe ser idéntico al de leer el modelo completo. */
class MetricsSynchronizerLeanReadTest extends TestCase
{
    use DatabaseTransactions;

    private string $previousSqlMode = '';

    private string $roomId = '951000000000000001';

    protected function setUp() : void
    {
        parent::setUp();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $this->previousSqlMode = (string) DB::selectOne('SELECT @@SESSION.sql_mode AS m')->m;
        DB::statement("SET SESSION sql_mode = ''");
        if (! GameStatus::where('code', 'ACTIVE')->exists()) {
            GameStatus::create(['code' => 'ACTIVE', 'label' => 'ACTIVE']);
        }
        DB::table('bingo_rooms')->insert([
            'id' => $this->roomId, 'status_id' => GameStatus::where('code', 'ACTIVE')->value('id'), 'creator_user_id' => '1', 'paid_prizes' => 'N',
            'prize_pool' => 0, 'uuid_code' => 'LEAN-1', 'total_players' => 0, 'total_cards' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown() : void
    {
        DB::statement('SET SESSION sql_mode = ?', [$this->previousSqlMode]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        parent::tearDown();
    }

    #[Test]
    public function a_lot_without_breakdown_is_reported_as_legacy_and_blocks_financial_reconciliation() : void
    {
        $this->lot(1, 2, $this->breakdown('seller', '1', 10.0, 7.5));
        $this->lot(2, 2, null, saleAmount: 5);

        $result = app(BingoRoomMetricsSynchronizer::class)->synchronize($this->roomId);

        $this->assertFalse($result['financials_reconciled']);
        $this->assertSame(['952000000000000002'], $result['legacy_lots']);
    }

    #[Test]
    public function sums_valid_lots_by_currency_skips_demo_and_falls_back_to_the_lot_currency() : void
    {
        $this->lot(1, 4, $this->breakdown('seller', '1', 10.0, 7.5));
        $this->lot(2, 2, $this->breakdown('seller', '1', 5.0, 3.75));
        $this->lot(3, 3, $this->breakdown('demo', '1', 99.0, 99.0));
        // currency_id en JSON nulo: usa la del lote.
        $this->lot(4, 1, array_replace($this->breakdown('seller', null, 2.0, 1.5), []), currency: '2');

        $result = app(BingoRoomMetricsSynchronizer::class)->synchronize($this->roomId);

        $room = BingoRoom::find($this->roomId);
        $this->assertTrue($result['financials_reconciled']);
        $this->assertSame(10, (int) $room->total_cards); // 4 + 2 + 3 + 1: el conteo incluye demo, como antes
        $this->assertEqualsWithDelta(17.0, (float) $room->total_sales, 0.001);
        $this->assertEqualsWithDelta(12.75, (float) $room->prize_pool, 0.001);
        $this->assertEqualsWithDelta(15.0, (float) $room->metrics_by_currency['1']['total_sales'], 0.001);
        $this->assertEqualsWithDelta(2.0, (float) $room->metrics_by_currency['2']['total_sales'], 0.001);
    }

    private function breakdown(string $channel, ?string $currency, float $sales, float $pool) : array
    {
        return [
            'version' => 1, 'channel' => $channel, 'currency_id' => $currency,
            'room_usd' => ['total_sales' => $sales, 'prize_pool' => $pool, 'rke_commission' => 0, 'room_commission' => 0, 'seller_commission' => 0],
            'room_local' => ['total_sales' => $sales, 'total_cards' => 1, 'prize_pool' => $pool],
        ];
    }

    private function lot(int $n, int $cards, ?array $breakdown, string $currency = '1', float $saleAmount = 1) : void
    {
        DB::table('bingo_card_lots')->insert([
            'id' => (string) (952000000000000000 + $n), 'room_id' => $this->roomId, 'room_user_id' => (string) (953000000000000000 + $n),
            'status' => 'ACTIVE', 'card_count' => $cards, 'sale_amount' => $saleAmount, 'currency_id' => $currency,
            'financial_breakdown' => $breakdown === null ? null : json_encode($breakdown), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
