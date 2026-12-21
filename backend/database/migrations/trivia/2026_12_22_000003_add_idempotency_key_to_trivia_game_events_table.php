<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Clave de idempotencia de las acciones de jugador registradas en
 * trivia_game_events (hoy, habilidades de Trivia Battle): repetir la misma
 * acción no puede registrarla ni cobrarla dos veces. El índice único es parcial
 * para no afectar a los eventos que no la usan.
 */
return new class extends Migration
{
    private const INDEX = 'trivia_game_events_idempotency_unique';

    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        DB::connection('pgsql_trivia')->statement('DROP INDEX IF EXISTS ' . self::INDEX);

        if ($schema->hasColumn('trivia_game_events', 'idempotency_key')) {
            $schema->table('trivia_game_events', function(Blueprint $table) {
                $table->dropColumn('idempotency_key');
            });
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasColumn('trivia_game_events', 'idempotency_key')) {
            $schema->table('trivia_game_events', function(Blueprint $table) {
                $table->string('idempotency_key', 64)->nullable()->after('source');
            });
        }

        DB::connection('pgsql_trivia')->statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS ' . self::INDEX
            . ' ON trivia_game_events (game_id, player_id, idempotency_key) WHERE idempotency_key IS NOT NULL',
        );
    }
};
