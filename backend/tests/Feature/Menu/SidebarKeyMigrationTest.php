<?php

namespace Tests\Feature\Menu;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** La migración que acompaña el movimiento de ítems conserva visibilidad por rol y favoritos. */
class SidebarKeyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private object $migration;

    protected function setUp() : void
    {
        parent::setUp();
        $this->migration = require database_path('migrations/2026_12_30_100000_move_sidebar_items_to_cash_and_reports_menus.php');
    }

    public function test_exclusions_and_favorites_follow_the_moved_items_and_can_be_rolled_back() : void
    {
        $role = $this->role('seller');
        $user = User::factory()->create();
        $this->visibility('games_bingo.card_payments_review', $role->id, false, 3);
        $this->visibility('system.retention', $role->id, true, null);
        $this->visibility('games_bingo.my_games', $role->id, false, null); // no se mueve
        $this->favorite($user->id, 'wallet.usdt_deposit_review');
        $this->favorite($user->id, 'games_bingo.bingo_winners'); // no se mueve

        $this->migration->up();

        $this->assertSame(0, DB::table('sidebar_menu_visibilities')->where('item_key', 'games_bingo.card_payments_review')->count());
        $moved = DB::table('sidebar_menu_visibilities')->where('item_key', 'cash.card_payments_review')->first();
        $this->assertFalse((bool) $moved->is_visible);
        $this->assertSame(3, (int) $moved->sort_order, 'El orden personalizado también viaja');
        $this->assertSame(1, DB::table('sidebar_menu_visibilities')->where('item_key', 'reports.retention')->count());
        $this->assertSame(1, DB::table('sidebar_menu_visibilities')->where('item_key', 'games_bingo.my_games')->count());
        $this->assertSame(['cash.usdt_deposit_review', 'games_bingo.bingo_winners'], DB::table('user_sidebar_favorites')->orderBy('item_key')->pluck('item_key')->all());

        $this->migration->down();

        $this->assertSame(1, DB::table('sidebar_menu_visibilities')->where('item_key', 'games_bingo.card_payments_review')->count());
        $this->assertSame(1, DB::table('sidebar_menu_visibilities')->where('item_key', 'system.retention')->count());
        $this->assertSame(1, DB::table('user_sidebar_favorites')->where('item_key', 'wallet.usdt_deposit_review')->count());
    }

    public function test_if_the_new_key_already_has_a_row_it_wins_and_the_old_one_is_dropped() : void
    {
        $role = $this->role('commerce');
        $user = User::factory()->create();
        $this->visibility('games_bingo.cash_closings', $role->id, false, null);
        $this->visibility('cash.cash_closings', $role->id, true, null); // ya configurada a mano tras el despliegue
        $this->favorite($user->id, 'games_bingo.cash_closings');
        $this->favorite($user->id, 'cash.cash_closings');

        $this->migration->up();

        $rows = DB::table('sidebar_menu_visibilities')->whereIn('item_key', ['games_bingo.cash_closings', 'cash.cash_closings'])->get();
        $this->assertCount(1, $rows);
        $this->assertSame('cash.cash_closings', $rows[0]->item_key);
        $this->assertTrue((bool) $rows[0]->is_visible, 'Se conserva la fila nueva');
        $this->assertSame(['cash.cash_closings'], DB::table('user_sidebar_favorites')->pluck('item_key')->all());
    }

    private function favorite(string $userId, string $key) : void
    {
        DB::table('user_sidebar_favorites')->insert([
            'id' => (string) (800000000000000000 + random_int(1, 99999999999)), 'user_id' => $userId, 'item_key' => $key,
            'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function role(string $name) : Role
    {
        $role = new Role(['name' => $name, 'guard_name' => 'web', 'prefix' => $name, 'type' => 'web', 'status' => true]);
        $role->id = (string) (600000000000000000 + random_int(1, 99999999));
        $role->save();

        return $role;
    }

    private function visibility(string $key, string $roleId, bool $visible, ?int $order) : void
    {
        DB::table('sidebar_menu_visibilities')->insert([
            'id' => (string) (700000000000000000 + random_int(1, 99999999999)), 'item_key' => $key, 'role_id' => $roleId,
            'is_visible' => $visible, 'sort_order' => $order, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
