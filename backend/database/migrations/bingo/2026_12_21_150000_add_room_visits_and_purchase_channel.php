<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 1) bingo_room_visits: embudo de la sala. Un registro por jugador y sala con la
 *    primera/última visita al lobby y de dónde llegó; la conversión se calcula
 *    contra bingo_room_users (compra) sin duplicar el dato.
 * 2) bingo_card_lots.channel / purchase_ip: canal (web, mobile, pos) e IP de la
 *    compra, para ver qué canal rinde y detectar compras en ráfaga o IP compartida.
 *    Los lotes anteriores quedan con NULL (no se guardó).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::dropIfExists('bingo_room_visits');

        Schema::table('bingo_card_lots', function(Blueprint $table) {
            foreach (['channel', 'purchase_ip'] as $col) {
                if (Schema::hasColumn('bingo_card_lots', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    public function up() : void
    {
        if (! Schema::hasTable('bingo_room_visits')) {
            Schema::create('bingo_room_visits', function(Blueprint $table) {
                $table->snowflake('id')->primary();
                $table->foreignSnowflake('room_id');
                $table->foreignSnowflake('user_id');
                $table->string('source', 20)->default('direct');
                $table->unsignedInteger('visits_count')->default(1);
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->unique(['room_id', 'user_id'], 'uq_bingo_room_visits_room_user');
                $table->index(['room_id', 'source'], 'idx_bingo_room_visits_room_source');
                $table->index('first_seen_at', 'idx_bingo_room_visits_first_seen');
            });
        }

        if (! Schema::hasColumn('bingo_card_lots', 'channel')) {
            Schema::table('bingo_card_lots', function(Blueprint $table) {
                $table->string('channel', 10)->nullable()->comment('web | mobile | pos');
                $table->string('purchase_ip', 45)->nullable();
                $table->index(['room_id', 'purchase_ip'], 'idx_bingo_card_lots_room_ip');
            });
        }
    }
};
