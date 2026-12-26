<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * bingo:start-pending-draws y check:expired-bingo-rooms corren cada minuto filtrando por
 * `unix_date <= ahora`; sin índice recorrían toda la tabla de configuraciones, que crece con cada
 * sala (las automáticas se generan cada hora).
 */
return new class extends Migration
{
    private const INDEX = 'idx_bingo_rooms_config_unix_date';

    public function down() : void
    {
        if (Schema::hasIndex('bingo_rooms_config', self::INDEX)) {
            Schema::table('bingo_rooms_config', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }

    public function up() : void
    {
        if (! Schema::hasIndex('bingo_rooms_config', self::INDEX)) {
            Schema::table('bingo_rooms_config', fn (Blueprint $table) => $table->index('unix_date', self::INDEX));
        }
    }
};
