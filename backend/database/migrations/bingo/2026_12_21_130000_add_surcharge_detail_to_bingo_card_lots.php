<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Detalle por lote de cartones personalizados/especiales y de sus recargos
 * (moneda del lote), para métricas exactas sin reconstruir precios.
 * Los lotes anteriores solo tienen backfill de cantidades; sus recargos
 * quedan en 0 (no se guardaron y no son reconstruibles).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('bingo_card_lots', function(Blueprint $table) {
            foreach (['custom_count', 'moved_free_space_count', 'special_count', 'custom_surcharge_amount', 'special_surcharge_amount'] as $col) {
                if (Schema::hasColumn('bingo_card_lots', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    public function up() : void
    {
        if (Schema::hasColumn('bingo_card_lots', 'custom_count')) {
            return;
        }

        Schema::table('bingo_card_lots', function(Blueprint $table) {
            $table->unsignedInteger('custom_count')->default(0)->after('has_custom_cards')
                ->comment('Cartones del lote con números elegidos por el jugador');
            $table->unsignedInteger('moved_free_space_count')->default(0)->after('custom_count')
                ->comment('Cartones personalizados que movieron la casilla libre');
            $table->unsignedInteger('special_count')->default(0)->after('moved_free_space_count')
                ->comment('Cartones especiales (dorados) del lote');
            $table->decimal('custom_surcharge_amount', 12, 2)->default(0)->after('special_count')
                ->comment('Recargo cobrado por personalizar/mover la libre (moneda del lote)');
            $table->decimal('special_surcharge_amount', 12, 2)->default(0)->after('custom_surcharge_amount')
                ->comment('Recargo cobrado por cartones especiales (moneda del lote)');
        });

        DB::statement('UPDATE bingo_card_lots SET custom_count = (SELECT COUNT(*) FROM bingo_cards c WHERE c.card_lot_id = bingo_card_lots.id AND c.is_custom_card = 1) WHERE has_custom_cards = 1');
        DB::statement('UPDATE bingo_card_lots SET special_count = (SELECT COUNT(*) FROM bingo_cards c WHERE c.card_lot_id = bingo_card_lots.id AND c.is_special = 1)');
    }
};
