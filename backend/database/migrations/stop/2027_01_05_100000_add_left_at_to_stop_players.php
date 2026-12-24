<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Jugador que abandonó una partida en curso: conserva su puntaje en la clasificación pero ya no responde. */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('stop_players', fn (Blueprint $t) => $t->dropColumn('left_at'));
    }

    public function up() : void
    {
        Schema::table('stop_players', fn (Blueprint $t) => $t->timestamp('left_at')->nullable()->after('position'));
    }
};
