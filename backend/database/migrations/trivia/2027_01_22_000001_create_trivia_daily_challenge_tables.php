<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Reto diario de Trivia: las mismas preguntas para todos ese día, en solitario, sin dinero. Un intento por jugador y día.
 * El servidor mide el tiempo de cada pregunta (question_sent_ms) igual que en las salas en vivo.
 */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');
        $schema->dropIfExists('trivia_daily_answers');
        $schema->dropIfExists('trivia_daily_attempts');
        $schema->dropIfExists('trivia_daily_challenges');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasTable('trivia_daily_challenges')) {
            $schema->create('trivia_daily_challenges', function(Blueprint $table) {
                $table->string('id', 20)->primary();
                $table->date('challenge_date')->unique();
                $table->json('question_ids'); // en el orden en que se juegan
                $table->timestamp('created_at')->useCurrent();
            });
        }

        if (! $schema->hasTable('trivia_daily_attempts')) {
            $schema->create('trivia_daily_attempts', function(Blueprint $table) {
                $table->string('id', 20)->primary();
                $table->string('challenge_id', 20);
                $table->string('user_id', 20);
                $table->unsignedSmallInteger('current_index')->default(0); // preguntas ya respondidas
                $table->unsignedBigInteger('question_sent_ms')->nullable(); // null = esperando que el jugador pida la siguiente
                $table->unsignedInteger('score')->default(0);
                $table->unsignedSmallInteger('correct_count')->default(0);
                $table->unsignedInteger('total_time_ms')->default(0);
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('finished_at')->nullable();

                $table->foreign('challenge_id')->references('id')->on('trivia_daily_challenges')->onDelete('cascade');
                $table->unique(['challenge_id', 'user_id']);
                $table->index(['challenge_id', 'finished_at', 'score']);
                $table->index(['user_id', 'finished_at']);
            });
        }

        if (! $schema->hasTable('trivia_daily_answers')) {
            $schema->create('trivia_daily_answers', function(Blueprint $table) {
                $table->string('id', 20)->primary();
                $table->string('attempt_id', 20);
                $table->string('question_id', 20);
                $table->smallInteger('selected_option_index'); // -1 = sin responder a tiempo
                $table->boolean('is_correct');
                $table->unsignedInteger('points')->default(0);
                $table->unsignedInteger('response_time_ms');

                $table->foreign('attempt_id')->references('id')->on('trivia_daily_attempts')->onDelete('cascade');
                $table->unique(['attempt_id', 'question_id']);
            });
        }
    }
};
