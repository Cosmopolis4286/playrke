<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Índices de los barridos que corren cada minuto (stop:sweep) y de la retención diaria: sin ellos recorrían todas las
 * rondas, partidas y salas del historial (90 días) filtrando por estado y fecha.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('stop_rounds', function(Blueprint $t) {
            $t->dropIndex('stop_rounds_status_ends_at_idx');
            $t->dropIndex('stop_rounds_status_grace_ends_at_idx');
        });
        Schema::table('stop_games', fn (Blueprint $t) => $t->dropIndex('stop_games_status_created_at_idx'));
        Schema::table('stop_rooms', fn (Blueprint $t) => $t->dropIndex('stop_rooms_status_updated_at_idx'));
    }

    public function up() : void
    {
        Schema::table('stop_rounds', function(Blueprint $t) {
            $t->index(['status', 'ends_at'], 'stop_rounds_status_ends_at_idx');
            $t->index(['status', 'grace_ends_at'], 'stop_rounds_status_grace_ends_at_idx');
        });
        Schema::table('stop_games', fn (Blueprint $t) => $t->index(['status', 'created_at'], 'stop_games_status_created_at_idx'));
        Schema::table('stop_rooms', fn (Blueprint $t) => $t->index(['status', 'updated_at'], 'stop_rooms_status_updated_at_idx'));
    }
};
