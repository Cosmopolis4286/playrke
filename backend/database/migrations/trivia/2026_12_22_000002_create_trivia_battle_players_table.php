<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Estado duradero de Trivia Battle por jugador y partida: energía (0-100),
 * enfriamientos y efectos activos. PostgreSQL es la fuente de verdad; Redis, si
 * se usa, es solo una proyección reconstruible desde aquí.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_battle_players');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasTable('trivia_battle_players')) {
            return;
        }

        $schema->create('trivia_battle_players', function(Blueprint $table) {
            $table->string('id', 20)->primary();
            $table->string('game_id', 20);
            $table->string('player_id', 20);
            $table->unsignedSmallInteger('energy')->default(0);
            $table->jsonb('cooldowns')->default('{}'); // habilidad => pregunta hasta la que no puede usarse
            $table->jsonb('effects')->default('[]');   // efectos activos (escudo, reloj reducido, ...)
            $table->unsignedInteger('version')->default(0); // +1 por cada cambio de estado
            $table->timestamps();

            $table->foreign('game_id')->references('id')->on('trivia_games')->onDelete('cascade');
            $table->unique(['game_id', 'player_id']);
        });
    }
};
