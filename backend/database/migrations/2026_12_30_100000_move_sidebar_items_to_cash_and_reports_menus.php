<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Migración de datos: acompaña la reorganización del sidebar que movió ítems entre menús.
 *
 * SidebarMenuService arma la clave de cada subitem como "{padre}.{hijo}" y esa clave es la que
 * guardan la matriz de visibilidad por rol (sidebar_menu_visibilities: visibilidad y orden) y los
 * favoritos de cada usuario (user_sidebar_favorites). Mover un ítem a otro padre sin renombrar sus
 * filas las dejaría huérfanas: se perderían las exclusiones por rol (un ítem oculto a un rol
 * volvería a mostrarse) y los accesos directos de los usuarios.
 *
 * Si ya existiera una fila con la clave nueva para el mismo rol/usuario (p. ej. se configuró a mano
 * después del despliegue), se conserva esa y se descarta la vieja.
 */
return new class extends Migration
{
    /** @var array<string, string> clave vieja => clave nueva */
    private const KEY_RENAMES = [
        // Bingo y Billetera → Caja y pagos
        'games_bingo.card_payments_review' => 'cash.card_payments_review',
        'games_bingo.cash_closings' => 'cash.cash_closings',
        'games_bingo.agency_remittances' => 'cash.agency_remittances',
        'wallet.usdt_deposit_review' => 'cash.usdt_deposit_review',
        'wallet.payment_orders' => 'cash.payment_orders',
        // Bingo y Sistema → Informes
        'games_bingo.bingo_player_metrics' => 'reports.bingo_player_metrics',
        'system.retention' => 'reports.retention',
        'system.referral_conversion' => 'reports.referral_conversion',
        'system.acquisition' => 'reports.acquisition',
        'system.deposit_funnel' => 'reports.deposit_funnel',
        'system.wallet_liability' => 'reports.wallet_liability',
        'system.review_sla' => 'reports.review_sla',
        'system.notification_stats' => 'reports.notification_stats',
        'system.outcomes' => 'reports.outcomes',
    ];

    public function down() : void
    {
        $this->rename(array_flip(self::KEY_RENAMES));
    }

    public function up() : void
    {
        $this->rename(self::KEY_RENAMES);
    }

    /** @param array<string, string> $renames */
    private function rename(array $renames) : void
    {
        DB::transaction(function() use ($renames) : void {
            foreach ($renames as $from => $to) {
                $this->renameIn('sidebar_menu_visibilities', 'role_id', $from, $to);
                $this->renameIn('user_sidebar_favorites', 'user_id', $from, $to);
            }
        });
    }

    private function renameIn(string $table, string $ownerColumn, string $from, string $to) : void
    {
        foreach (DB::table($table)->where('item_key', $from)->get() as $row) {
            $taken = DB::table($table)->where('item_key', $to)->where($ownerColumn, $row->{$ownerColumn})->exists();

            if ($taken) {
                DB::table($table)->where('id', $row->id)->delete();

                continue;
            }

            DB::table($table)->where('id', $row->id)->update(['item_key' => $to]);
        }
    }
};
