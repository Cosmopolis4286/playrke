<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Señales de posible trampa detectadas al terminar cada partida (StopIntegrityService). Son indicios para que una
 * persona los revise: no sancionan ni cambian puntos. Se borran con la partida (retención).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('stop_integrity_signals');
    }

    public function up() : void
    {
        Schema::create('stop_integrity_signals', function(Blueprint $table) {
            $table->id();
            $table->foreignSnowflake('game_id')->constrained('stop_games')->cascadeOnDelete();
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignSnowflake('other_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('type', 30); // instant_answers | shared_answers
            $table->unsignedInteger('count')->default(0);
            $table->json('detail')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['game_id', 'type'], 'idx_stop_signals_game_type');
            $table->index(['user_id', 'created_at'], 'idx_stop_signals_user');
            $table->index('created_at', 'idx_stop_signals_created');
        });
    }
};
