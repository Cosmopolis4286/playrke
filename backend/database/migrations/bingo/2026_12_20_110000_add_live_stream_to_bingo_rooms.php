<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Bingo En Vivo:
 *  - live_stream_url: enlace (YouTube/Twitch/Vimeo, forma canónica) de la
 *    transmisión del presentador, incrustada en la pantalla de juego.
 *  - draw_pacing en las plantillas automáticas: las salas generadas heredan el
 *    modo En Vivo (AUTO | HOST).
 */
return new class extends Migration
{
    public function down() : void
    {
        foreach (['bingo_rooms_config' => ['live_stream_url'], 'bingo_rooms_automatic' => ['live_stream_url', 'draw_pacing']] as $tableName => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($tableName, $column)) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }

    public function up() : void
    {
        if (! Schema::hasColumn('bingo_rooms_config', 'live_stream_url')) {
            Schema::table('bingo_rooms_config', function(Blueprint $table) {
                $table->string('live_stream_url', 255)->nullable()->after('draw_pacing')
                    ->comment('Transmisión del presentador (YouTube/Twitch/Vimeo, forma canónica)');
            });
        }

        Schema::table('bingo_rooms_automatic', function(Blueprint $table) {
            if (! Schema::hasColumn('bingo_rooms_automatic', 'draw_pacing')) {
                $table->string('draw_pacing', 10)->default('AUTO')->after('in_live')
                    ->comment('AUTO = sistema canta; HOST = presentador (heredado por las salas generadas)');
            }
            if (! Schema::hasColumn('bingo_rooms_automatic', 'live_stream_url')) {
                $table->string('live_stream_url', 255)->nullable()->after('draw_pacing')
                    ->comment('Transmisión del presentador (heredada por las salas generadas)');
            }
        });
    }
};
