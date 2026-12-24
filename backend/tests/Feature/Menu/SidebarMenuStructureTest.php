<?php

namespace Tests\Feature\Menu;

use App\Services\Menu\SidebarMenuService;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Guardas de la estructura del sidebar: rutas reales, claves estables, grupos contiguos y permisos coherentes. */
class SidebarMenuStructureTest extends TestCase
{
    public function test_every_route_in_the_menu_exists() : void
    {
        foreach ((new SidebarMenuService)->menuStructure as $key => $item) {
            if (isset($item['route'])) {
                $this->assertTrue(Route::has($item['route']), "El menú '{$key}' apunta a una ruta inexistente: {$item['route']}");
            }
        }
        foreach ($this->items() as [$parent, $key, $item]) {
            $this->assertTrue(Route::has($item['route']), "El ítem '{$parent}.{$key}' apunta a una ruta inexistente: {$item['route']}");
        }
    }

    public function test_item_keys_that_users_may_have_as_favorites_or_visibility_rules_never_disappear() : void
    {
        // Los favoritos y la matriz de visibilidad guardan "padre.hijo": renombrar o mover uno los deja huérfanos.
        $legacy = [
            'games_bingo' => ['bingo_rooms', 'game_rooms', 'generate_card', 'card_payments_review', 'cash_closings', 'agency_remittances', 'my_games', 'responsible_gaming', 'bingo_cards_sold', 'bingo_winners', 'bingo_sales_report', 'bingo_player_metrics'],
            'games_trivia' => ['play', 'rooms', 'questions', 'games', 'leaderboard', 'stats', 'responsible_gaming', 'metrics'],
            'games_stop' => ['stop_play', 'stop_moderation'],
            'my_account' => ['my_profile_subsidiary', 'my_profile_commerce', 'commerce_economy_summary', 'my_profile_seller', 'my_profile_customer', 'my_profile_treasurer'],
            'business' => ['exchange_rates', 'my_sellers', 'my_subsidiaries', 'my_external_players', 'prizes', 'win_events'],
            'wallet' => ['directory', 'my_wallet', 'usdt_deposit', 'my_commissions', 'movements', 'usdt_deposit_review', 'deposit_accounts', 'movement_types', 'wallet_limits'],
            'marketplace' => ['browse', 'my_inventory', 'moderation'],
            'users' => ['permissions', 'all_users'],
            'system' => ['games_catalog', 'app-parameters', 'sidebar_menu', 'dashboard_widgets', 'audit', 'notification_stats', 'outcomes', 'retention', 'referral_conversion', 'wallet_liability', 'review_sla', 'acquisition', 'deposit_funnel', 'account_security', 'kyc', 'logs', 'jobs'],
        ];

        $structure = (new SidebarMenuService)->menuStructure;
        foreach ($legacy as $parent => $keys) {
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $structure[$parent]['submenu'], "Falta {$parent}.{$key}");
            }
        }
        foreach (['dashboard', 'games_bingo', 'games_trivia', 'games_stop', 'my_account', 'business', 'wallet', 'marketplace', 'users', 'system'] as $top) {
            $this->assertArrayHasKey($top, $structure);
        }
    }

    public function test_items_whose_route_is_superadmin_only_require_the_superadmin_permission() : void
    {
        $checked = 0;
        foreach ($this->items() as [$parent, $key, $item]) {
            $middleware = implode(' ', array_map('strval', Route::getRoutes()->getByName($item['route'])->gatherMiddleware()));
            if (preg_match('/(RoleMiddleware|role):superadmin($|\s)/', $middleware)) {
                $checked++;
                $this->assertSame('superadmin.access', $item['permission'] ?? null, "{$parent}.{$key} es solo de superadmin pero no lo exige en el menú");
            }
        }
        $this->assertGreaterThan(5, $checked, 'La comprobación no encontró rutas solo de superadmin: ¿cambió el nombre del middleware?');
    }

    public function test_no_two_items_of_one_menu_point_to_the_same_route() : void
    {
        foreach ((new SidebarMenuService)->menuStructure as $parentKey => $parent) {
            $routes = array_column($parent['submenu'] ?? [], 'route');
            $this->assertSame(array_values(array_unique($routes)), array_values($routes), "'{$parentKey}' repite una ruta");
        }
    }

    public function test_submenus_with_groups_keep_each_group_in_one_contiguous_run() : void
    {
        foreach ((new SidebarMenuService)->menuStructure as $parentKey => $parent) {
            if (! isset($parent['submenu'])) {
                continue;
            }
            $groups = array_map(fn ($i) => $i['group'] ?? null, array_values($parent['submenu']));
            if (count(array_filter($groups)) === 0) {
                continue;
            }

            $this->assertNotContains(null, $groups, "En '{$parentKey}' hay ítems con grupo y sin grupo mezclados.");
            $runs = [];
            foreach ($groups as $group) {
                if (end($runs) !== $group) {
                    $runs[] = $group;
                }
            }
            $this->assertSame(array_values(array_unique($runs)), $runs, "En '{$parentKey}' un grupo aparece en tramos separados: " . implode(' / ', $runs));
        }
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> [clave padre, clave hija, definición] */
    private function items() : array
    {
        $out = [];
        foreach ((new SidebarMenuService)->menuStructure as $parentKey => $parent) {
            foreach ($parent['submenu'] ?? [] as $key => $item) {
                $out[] = [$parentKey, $key, $item];
            }
        }

        return $out;
    }
}
