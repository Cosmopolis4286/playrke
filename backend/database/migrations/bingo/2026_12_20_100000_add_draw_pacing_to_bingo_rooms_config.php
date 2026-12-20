<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Bingo en vivo con presentador: quién marca el ritmo del sorteo.
 *   AUTO = el servidor canta una bola cada time_chip segundos (comportamiento actual).
 *   HOST = el presentador (host_user_id, o el creador si no hay) pide cada bola.
 * La bola SIGUE eligiéndola el servidor (CSPRNG) al pedirla: el presentador
 * controla cuándo, nunca cuál.
 */
return new class extends Migration
{
    public function down() : void
    {
        if (Schema::hasColumn('bingo_rooms_config', 'draw_pacing')) {
            Schema::table('bingo_rooms_config', function(Blueprint $table) {
                $table->dropColumn('draw_pacing');
            });
        }
    }

    public function up() : void
    {
        if (! Schema::hasColumn('bingo_rooms_config', 'draw_pacing')) {
            Schema::table('bingo_rooms_config', function(Blueprint $table) {
                $table->string('draw_pacing', 10)->default('AUTO')->after('game_variant')
                    ->comment('AUTO = servidor al ritmo de time_chip; HOST = el presentador pide cada bola');
            });
        }
    }
};
