<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Ranking semanal de ganadores: filtra por tipo de premio y ventana de fechas y agrupa por usuario. */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('platform_win_events', function(Blueprint $table) {
            $table->dropIndex('idx_win_events_ranking');
        });
    }

    public function up() : void
    {
        Schema::table('platform_win_events', function(Blueprint $table) {
            $table->index(['prize_kind', 'created_at', 'user_id'], 'idx_win_events_ranking');
        });
    }
};
