<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Reportes de jugadores sobre una pregunta del banco (respuesta incorrecta, confusa, desactualizada u ofensiva).
 * Un jugador reporta una pregunta una sola vez. Alimentan la revisión del banco: nunca desactivan la pregunta solos.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_question_reports');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasTable('trivia_question_reports')) {
            return;
        }

        $schema->create('trivia_question_reports', function(Blueprint $table) {
            $table->string('id', 20)->primary();
            $table->string('question_id', 20);
            $table->string('user_id', 20);
            $table->string('game_id', 20)->nullable();
            $table->string('reason', 20); // wrong_answer | unclear | outdated | offensive | other
            $table->string('note', 300)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('question_id')->references('id')->on('trivia_questions')->onDelete('cascade');
            $table->unique(['question_id', 'user_id']);
            $table->index(['question_id', 'resolved_at']);
            $table->index('created_at');
        });
    }
};
