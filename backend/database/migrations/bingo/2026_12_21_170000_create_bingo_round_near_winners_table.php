<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cuasi-ganadores: jugadores que, al declararse el ganador de una ronda, tenían
 * un cartón al que le faltaba exactamente 1 ficha para completar el patrón y no
 * ganaron esa ronda. Un registro por jugador y ronda. Solo métrica: sirve para
 * retención (quién estuvo cerca) y para validar que el sorteo es parejo.
 * Las rondas anteriores a este cambio no tienen dato.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('bingo_round_near_winners');
    }

    public function up() : void
    {
        if (Schema::hasTable('bingo_round_near_winners')) {
            return;
        }

        Schema::create('bingo_round_near_winners', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('room_id');
            $table->foreignSnowflake('round_id');
            $table->foreignSnowflake('user_id');
            $table->unsignedSmallInteger('cards_count')->default(1)->comment('Cartones del jugador a 1 ficha del patrón');
            $table->unsignedSmallInteger('balls_drawn')->default(0)->comment('Fichas cantadas cuando se declaró el ganador');
            $table->unsignedSmallInteger('winners_count')->default(1)->comment('Cartones ganadores de la ronda');
            $table->timestamps();

            $table->unique(['round_id', 'user_id'], 'uq_bingo_near_winners_round_user');
            $table->index(['room_id', 'user_id'], 'idx_bingo_near_winners_room_user');
            $table->index('created_at', 'idx_bingo_near_winners_created');
        });
    }
};
