<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cada uso de un power-up (50/50, doble puntos, saltar, tiempo extra): hasta ahora solo quedaba un
 * contador JSON por participante, sin saber en qué pregunta se usó ni si fue gratis o con ticket.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_powerup_uses');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasTable('trivia_powerup_uses')) {
            return;
        }

        $schema->create('trivia_powerup_uses', function(Blueprint $table) {
            $table->string('id', 20)->primary();
            $table->string('game_id', 20);
            $table->string('room_id', 20);
            $table->string('user_id', 20);
            $table->string('question_id', 20);
            $table->string('type', 20);                       // fifty_fifty | double_points | skip | extra_time
            $table->string('source', 10)->default('free');    // free (uso gratis por partida) | ticket (TRIVIA_HINT_TICKET)
            $table->timestamp('created_at')->useCurrent();

            $table->index(['type', 'created_at']);
            $table->index(['game_id', 'user_id']);
        });
    }
};
