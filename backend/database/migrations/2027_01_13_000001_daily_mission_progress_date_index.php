<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Sirve a las métricas por rango de fechas y a missions:prune (borrado por fecha): sin este índice ambos
 * recorren toda la tabla, que crece ~2 filas por jugador y día.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('user_daily_mission_progress', function(Blueprint $table) {
            $table->dropIndex('idx_udmp_date_mission');
        });
    }

    public function up() : void
    {
        Schema::table('user_daily_mission_progress', function(Blueprint $table) {
            $table->index(['date', 'daily_mission_id'], 'idx_udmp_date_mission');
        });
    }
};
