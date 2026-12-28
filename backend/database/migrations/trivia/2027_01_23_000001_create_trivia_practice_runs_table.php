<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Práctica de Trivia contra bots: partida en solitario con preguntas del banco y rivales simulados por el servidor.
 * No pasa por el motor de salas, así que no cuenta en estadísticas, premios ni señales anti-trampa.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_practice_runs');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasTable('trivia_practice_runs')) {
            return;
        }

        $schema->create('trivia_practice_runs', function(Blueprint $table) {
            $table->string('id', 20)->primary();
            $table->string('user_id', 20);
            $table->string('level', 10); // easy | medium | hard (nivel de los bots)
            $table->json('question_ids'); // en el orden en que se juegan
            $table->unsignedSmallInteger('current_index')->default(0); // preguntas ya respondidas
            $table->unsignedBigInteger('question_sent_ms')->nullable(); // null = esperando que pida la siguiente
            $table->unsignedInteger('score')->default(0);
            $table->unsignedSmallInteger('correct_count')->default(0);
            $table->unsignedInteger('total_time_ms')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('abandoned_at')->nullable(); // descartada al empezar otra: sigue contando para el tope diario

            $table->index(['user_id', 'created_at']);
        });
    }
};
