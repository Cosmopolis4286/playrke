<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Datos para métricas de Trivia:
 *  - trivia_game_questions: cuántos jugadores había y cuántos respondieron en cada pregunta
 *    (curva de abandono) — hasta ahora la tabla nunca se llenaba.
 *  - trivia_participants: cuándo salió del lobby y el detalle de una disputa de premio.
 *  - trivia_questions.times_used: nadie la incrementaba; se recalcula desde las respuestas.
 */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_game_questions', 'players_count')) {
            $schema->table('trivia_game_questions', function(Blueprint $table) {
                $table->dropColumn(['players_count', 'answered_count', 'correct_count']);
            });
        }

        if ($schema->hasColumn('trivia_participants', 'left_at')) {
            $schema->table('trivia_participants', function(Blueprint $table) {
                $table->dropIndex(['dispute_reason_code']);
                $table->dropColumn(['left_at', 'disputed_at', 'disputed_by_user_id', 'dispute_reason_code', 'dispute_reason']);
            });
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasColumn('trivia_game_questions', 'players_count')) {
            $schema->table('trivia_game_questions', function(Blueprint $table) {
                $table->unsignedInteger('players_count')->nullable()->comment('Jugadores en la partida al enviar la pregunta');
                $table->unsignedInteger('answered_count')->nullable()->comment('Respuestas recibidas al cerrar (incluye tardías)');
                $table->unsignedInteger('correct_count')->nullable();
            });
        }

        if (! $schema->hasColumn('trivia_participants', 'left_at')) {
            $schema->table('trivia_participants', function(Blueprint $table) {
                $table->timestamp('left_at')->nullable()->comment('Salió del lobby antes de empezar');
                $table->timestamp('disputed_at')->nullable();
                $table->string('disputed_by_user_id', 20)->nullable();
                $table->string('dispute_reason_code', 30)->nullable();
                $table->text('dispute_reason')->nullable();
                $table->index('dispute_reason_code');
            });

            // Las salidas anteriores ya están marcadas como abandonadas: se aproxima con updated_at.
            DB::connection('pgsql_trivia')->statement("UPDATE trivia_participants SET left_at = updated_at WHERE status = 'abandoned' AND left_at IS NULL");
        }

        if ($schema->hasTable('trivia_answers')) {
            DB::connection('pgsql_trivia')->statement(
                'UPDATE trivia_questions q SET times_used = s.games FROM (
                    SELECT question_id, COUNT(DISTINCT game_id) AS games FROM trivia_answers WHERE deleted_at IS NULL GROUP BY question_id
                ) s WHERE s.question_id = q.id AND q.times_used < s.games',
            );
        }
    }
};
