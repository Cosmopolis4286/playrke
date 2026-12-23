<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Movimientos que inicia el propio jugador (cuentan como actividad). */
    private const PLAYER_TYPES = ['PURCHASE', 'TRIVIA_ENTRY', 'DEPOSIT', 'WITHDRAWAL', 'MARKETPLACE_PURCHASE', 'CRYPTO_DEPOSIT', 'CRYPTO_WITHDRAWAL'];

    public function up() : void
    {
        if (Schema::hasTable('user_activity_days')) {
            return;
        }

        Schema::create('user_activity_days', function(Blueprint $table) {
            $table->foreignSnowflake('user_id');
            $table->date('activity_date');

            $table->primary(['user_id', 'activity_date']);
            $table->index('activity_date');
        });

        // Historia: días en que el jugador compró, depositó, retiró o jugó (no hay historial de logins anterior).
        $types = "'" . implode("','", self::PLAYER_TYPES) . "'";
        DB::statement("
            INSERT IGNORE INTO user_activity_days (user_id, activity_date)
            SELECT DISTINCT user_id, DATE(created_at) FROM wallet_movements
            WHERE type IN ({$types}) AND status IN ('COMPLETED', 'PENDING') AND user_id IS NOT NULL
        ");
    }

    public function down() : void
    {
        Schema::dropIfExists('user_activity_days');
    }
};
