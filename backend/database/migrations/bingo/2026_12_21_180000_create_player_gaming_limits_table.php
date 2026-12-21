<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Juego responsable: límites de gasto que el propio jugador se pone (diario,
 * semanal, mensual, en USD) y autoexclusión temporal. Bajar un límite aplica de
 * inmediato; subirlo o quitarlo queda en `pending_limits` y rige a las 24 h
 * (ver ResponsibleGamingService). Sin fila = sin límites.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('player_gaming_limits');
    }

    public function up() : void
    {
        if (Schema::hasTable('player_gaming_limits')) {
            return;
        }

        Schema::create('player_gaming_limits', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('user_id');
            $table->decimal('daily_limit_usd', 12, 2)->nullable();
            $table->decimal('weekly_limit_usd', 12, 2)->nullable();
            $table->decimal('monthly_limit_usd', 12, 2)->nullable();
            $table->json('pending_limits')->nullable()->comment('Subidas/quitas de límite que rigen en pending_effective_at');
            $table->timestamp('pending_effective_at')->nullable();
            $table->timestamp('self_excluded_until')->nullable();
            $table->timestamp('self_excluded_at')->nullable();
            $table->timestamps();

            $table->unique('user_id', 'uq_player_gaming_limits_user');
            $table->index('self_excluded_until', 'idx_player_gaming_limits_excluded');
        });
    }
};
