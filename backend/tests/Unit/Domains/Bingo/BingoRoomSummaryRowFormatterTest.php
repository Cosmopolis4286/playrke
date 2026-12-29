<?php

namespace Tests\Unit\Domains\Bingo;

use App\Domains\Games\Bingo\Services\Room\BingoRoomSummaryRowFormatter;
use Tests\TestCase;

/** La fila de "Salas" conserva banderas, columnas HTML y filtros tras extraerla de BingoRoomContextService. */
class BingoRoomSummaryRowFormatterTest extends TestCase
{
    public function test_creator_gets_flags_and_html_columns() : void
    {
        $row = $this->formatter()->enrich(
            ['id' => 'AB12', 'config_prizepooltype_label' => 'Bote Fijo'],
            $this->model(),
            ['authUserId' => '5', 'isAdmin' => false, 'isGlobalAdmin' => false, 'currencyMap' => collect(), 'commercesByCreator' => []],
        );

        $this->assertTrue($row['can_activate_now']);
        $this->assertTrue($row['can_manage_invitations']);
        $this->assertFalse($row['can_present'], 'el anfitrión es 7, no el creador');
        $this->assertSame('Fijo', $row['config_prizepooltype_label']);
        $this->assertSame(4, $row['total_cards']);
        $this->assertStringContainsString('/ 10', $row['total_cards_badge']);
        $this->assertStringContainsString('fa-pen"></i>3', $row['total_cards_badge']);
        $this->assertStringContainsString('room-players-cell__quota--full', $row['total_players_badge']);
        $this->assertStringContainsString('04/03 10:30', $row['code_start_badge']);
        $this->assertArrayNotHasKey('commerce_badge', $row);
    }

    public function test_host_can_present_and_admin_sees_commerce_column() : void
    {
        $row = $this->formatter()->enrich(
            ['id' => 'AB12'],
            $this->model(),
            ['authUserId' => '7', 'isAdmin' => false, 'isGlobalAdmin' => true, 'currencyMap' => collect(), 'commercesByCreator' => ['5' => ['type' => 'commerce', 'name' => 'Casa Uno']]],
        );

        $this->assertTrue($row['can_present']);
        $this->assertFalse($row['can_activate_now']);
        $this->assertStringContainsString('Casa Uno', $row['commerce_badge']);
        $this->assertSame('commerce', $row['creator_owner_type']);
    }

    private function formatter() : BingoRoomSummaryRowFormatter
    {
        return app(BingoRoomSummaryRowFormatter::class);
    }

    private function model(array $over = []) : object
    {
        $config = (object) array_merge([
            'unix_date' => 1,
            'from_house' => 'N',
            'start_mode' => 'MANUAL',
            'roomType' => (object) ['code' => 'VIP'],
            'draw_pacing' => 'HOST',
            'host_user_id' => '7',
            'creator_user_id' => '5',
            'min_cards_to_start' => 10,
            'max_players' => 2,
            'allowed_currencies' => [],
        ], $over['config'] ?? []);

        return (object) [
            'id' => 'R1',
            'config' => $config,
            'status' => (object) ['code' => 'ACTIVE'],
            'creator_user_id' => '5',
            'total_players' => 2,
            'total_cards' => 4,
            'cardLots' => collect([(object) ['has_custom_cards' => true, 'card_count' => 3]]),
            'cardPrizes' => collect([1]),
            'rounds' => collect(),
            'prize_pool' => 0,
            'metrics_by_currency' => [],
            'start_info' => '2027-03-04 10:30:00',
        ];
    }
}
