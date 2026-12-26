<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Índices para lecturas que recorren la historia de Trivia:
 *  - trivia_games(status, ended_at): trivia:retry-failed-prize-payouts y trivia:prune filtran partidas terminadas por fecha.
 *  - trivia_scores(created_at): el ranking por semana o mes filtra por fecha de creación.
 * IF NOT EXISTS: la migración se puede repetir sin error.
 */
return new class extends Migration
{
    public function down() : void
    {
        $db = DB::connection('pgsql_trivia');
        $db->statement('DROP INDEX IF EXISTS trivia_games_status_ended_at_index');
        $db->statement('DROP INDEX IF EXISTS trivia_scores_created_at_index');
    }

    public function up() : void
    {
        $db = DB::connection('pgsql_trivia');
        $db->statement('CREATE INDEX IF NOT EXISTS trivia_games_status_ended_at_index ON trivia_games (status, ended_at)');
        $db->statement('CREATE INDEX IF NOT EXISTS trivia_scores_created_at_index ON trivia_scores (created_at)');
    }
};
