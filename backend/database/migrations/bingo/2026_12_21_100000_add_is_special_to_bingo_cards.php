<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cartón especial (dorado): se compra con recargo y solo cambia la
 * presentación/utilidades; no altera las probabilidades de ganar.
 */
return new class extends Migration
{
    public function down() : void
    {
        if (Schema::hasColumn('bingo_cards', 'is_special')) {
            Schema::table('bingo_cards', function(Blueprint $table) {
                $table->dropColumn('is_special');
            });
        }
    }

    public function up() : void
    {
        if (! Schema::hasColumn('bingo_cards', 'is_special')) {
            Schema::table('bingo_cards', function(Blueprint $table) {
                $table->boolean('is_special')->default(false)->after('is_custom_card');
            });
        }
    }
};
