<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Libro de movimientos de XP + columnas de user_levels a bigint (la curva 1000 x 1,2^(n-1) supera el int de 32 bits
 * hacia el nivel 81) + índice para el ranking por XP total.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('user_levels', function(Blueprint $table) {
            $table->dropIndex('idx_user_levels_total_xp');
        });
        Schema::dropIfExists('xp_transactions');
    }

    public function up() : void
    {
        Schema::create('xp_transactions', function(Blueprint $table) {
            $table->snowflake('id')->primary();
            $table->foreignSnowflake('user_id')->constrained('users')->cascadeOnDelete();
            $table->bigInteger('amount')->comment('Con signo: positivo = grant, negativo = reversión');
            $table->string('source', 30)->comment('game, mission, achievement, referral, admin, bridge, external_conversion, revert, other');
            $table->string('reason', 255)->nullable();
            $table->bigInteger('total_after');
            $table->unsignedInteger('level_after');
            $table->foreignSnowflake('causer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at'], 'idx_xp_tx_user_created');
            $table->index(['created_at', 'source'], 'idx_xp_tx_created_source');
        });

        Schema::table('user_levels', function(Blueprint $table) {
            $table->bigInteger('current_xp')->default(0)->change();
            $table->bigInteger('total_xp')->default(0)->change();
            $table->bigInteger('xp_to_next_level')->default(1000)->change();
            $table->index('total_xp', 'idx_user_levels_total_xp');
        });
    }
};
