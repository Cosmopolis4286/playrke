<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Invitaciones directas del anfitrión a un usuario para una sala en espera (pública o privada). */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('stop_invitations');
    }

    public function up() : void
    {
        Schema::create('stop_invitations', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('game_id')->constrained('stop_games')->cascadeOnDelete();
            $table->foreignSnowflake('inviter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignSnowflake('invitee_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 10)->default('pending'); // pending | accepted | declined | expired
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Una sola invitación por sala y usuario: reinvitar a quien rechazó no es posible.
            $table->unique(['game_id', 'invitee_id']);
            $table->index(['invitee_id', 'status']);
        });
    }
};
