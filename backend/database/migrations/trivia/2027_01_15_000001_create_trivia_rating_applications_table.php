<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Partidas cuyo efecto ya se aplicó a la puntuación de habilidad. Sustituye al marcador en caché del job de cierre
 * (si Redis se vaciaba, el reintento sumaba la partida dos veces): la clave primaria hace la aplicación idempotente.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_rating_applications');
    }

    public function up() : void
    {
        if (Schema::connection('pgsql_trivia')->hasTable('trivia_rating_applications')) {
            return;
        }

        Schema::connection('pgsql_trivia')->create('trivia_rating_applications', function(Blueprint $table) {
            $table->string('game_id', 64)->primary();
            $table->unsignedSmallInteger('players');
            $table->timestamp('applied_at')->useCurrent();
            $table->index('applied_at');
        });
    }
};
