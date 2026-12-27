<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Estadísticas acumuladas por jugador. Aparte de las partidas porque la retención borra las salas terminadas
 * (STOP_RETENTION_GAMES_DAYS): sin esta tabla el historial y el ranking se perderían con ellas.
 * Se actualiza al terminar cada partida (StopPlayerStatsService).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('stop_player_stats');
    }

    public function up() : void
    {
        Schema::create('stop_player_stats', function(Blueprint $table) {
            $table->foreignSnowflake('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('games_played')->default(0);
            $table->unsignedInteger('games_won')->default(0);
            $table->bigInteger('total_points')->default(0);
            $table->integer('best_game_score')->default(0);
            $table->unsignedInteger('answers_total')->default(0);
            $table->unsignedInteger('answers_valid')->default(0);
            $table->unsignedInteger('stops_pressed')->default(0);
            $table->timestamp('last_played_at')->nullable();
            $table->timestamps();

            // Ranking: más victorias, y a igualdad más puntos.
            $table->index(['games_won', 'total_points'], 'idx_stop_stats_ranking');
        });
    }
};
