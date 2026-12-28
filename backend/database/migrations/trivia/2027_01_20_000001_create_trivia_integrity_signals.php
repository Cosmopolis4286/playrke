<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Señales de posible trampa al terminar una partida de Trivia (TriviaIntegrityService). Son indicios para revisar a
 * mano (`trivia:signals`): no sancionan ni cambian puntos ni premios. Se conservan aunque la retención borre las
 * respuestas. Además, cada respuesta guarda una huella de la red (ip_hash, HMAC: nunca la IP) para detectar jugadores
 * de una misma partida conectados desde el mismo sitio.
 */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');
        $schema->dropIfExists('trivia_integrity_signals');

        if ($schema->hasColumn('trivia_answers', 'ip_hash')) {
            $schema->table('trivia_answers', fn (Blueprint $t) => $t->dropColumn('ip_hash'));
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasColumn('trivia_answers', 'ip_hash')) {
            $schema->table('trivia_answers', function(Blueprint $table) {
                $table->string('ip_hash', 16)->nullable()->comment('HMAC truncado de la IP (anti-trampa); no es la IP');
            });
        }

        if (! $schema->hasTable('trivia_integrity_signals')) {
            $schema->create('trivia_integrity_signals', function(Blueprint $table) {
                $table->string('id', 20)->primary();
                $table->string('game_id', 20);
                $table->string('user_id', 20);
                $table->string('other_user_id', 20)->nullable();
                $table->string('type', 30); // uniform_timing | fast_perfect | shared_wrong | shared_network
                $table->unsignedInteger('count')->default(0);
                $table->json('detail')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['game_id', 'type']);
                $table->index(['user_id', 'created_at']);
                $table->index('created_at');
            });
        }
    }
};
