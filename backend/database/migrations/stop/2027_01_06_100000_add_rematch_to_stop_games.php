<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Revancha: la partida terminada apunta a la sala nueva que su anfitrión creó con los mismos ajustes (una sola). */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('stop_games', fn (Blueprint $t) => $t->dropColumn('rematch_game_id'));
    }

    public function up() : void
    {
        Schema::table('stop_games', fn (Blueprint $t) => $t->foreignSnowflake('rematch_game_id')->nullable()->after('room_id'));
    }
};
