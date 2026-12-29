<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Jugadores expulsados de una sala (por su anfitrión o por un admin): no pueden volver a entrar a ESA sala, ni por
 * código ni por invitación. Es por partida: no impide jugar con esa persona en otra sala.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('stop_game_bans');
    }

    public function up() : void
    {
        Schema::create('stop_game_bans', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('game_id')->constrained('stop_games')->cascadeOnDelete();
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignSnowflake('by_user_id')->constrained('users')->cascadeOnDelete(); // quién expulsó (host o admin)
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['game_id', 'user_id']);
        });
    }
};
