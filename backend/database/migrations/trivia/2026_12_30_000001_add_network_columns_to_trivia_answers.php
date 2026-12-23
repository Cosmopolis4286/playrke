<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Latencia por dispositivo y red: con qué dispositivo y conexión respondió el jugador y cuánto
 * tardó en llegar la respuesta (tiempo medido por el servidor menos el que reporta el cliente).
 */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_answers', 'device')) {
            $schema->table('trivia_answers', function(Blueprint $table) {
                $table->dropColumn(['device', 'network_type', 'client_response_ms', 'net_delay_ms']);
            });
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_answers', 'device')) {
            return;
        }

        $schema->table('trivia_answers', function(Blueprint $table) {
            $table->string('device', 10)->nullable()->comment('mobile | tablet | desktop | other (del user-agent)');
            $table->string('network_type', 10)->nullable()->comment('slow-2g | 2g | 3g | 4g (navigator.connection, si el navegador lo expone)');
            $table->unsignedInteger('client_response_ms')->nullable()->comment('Tiempo que dice el cliente (informativo)');
            $table->integer('net_delay_ms')->nullable()->comment('Servidor − cliente, mín. 0: retraso aproximado de la respuesta');
            $table->index(['device', 'network_type']);
        });
    }
};
