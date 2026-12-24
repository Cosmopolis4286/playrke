<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Reportes de respuestas: un jugador marca la respuesta de otro como ofensiva/spam; uno por respuesta y jugador. */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('stop_answer_reports');
    }

    public function up() : void
    {
        Schema::create('stop_answer_reports', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('answer_id')->constrained('stop_answers')->cascadeOnDelete();
            $table->foreignSnowflake('round_id')->constrained('stop_rounds')->cascadeOnDelete();
            $table->foreignSnowflake('game_id')->constrained('stop_games')->cascadeOnDelete();
            $table->foreignSnowflake('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 15); // offensive | spam | other
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['answer_id', 'reporter_id']);
            $table->index(['game_id', 'reporter_id']);
            $table->index('round_id');
        });
    }
};
