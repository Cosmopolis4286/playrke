<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Trivia PvP: cola de búsqueda de partida. Un ticket = un jugador buscando mesa de N con una entrada en una moneda.
 * No se cobra al buscar: la entrada se cobra al emparejar (JoinRoomAction), así que cancelar o vencer no mueve dinero.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_pvp_tickets');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasTable('trivia_pvp_tickets')) {
            return;
        }

        $schema->create('trivia_pvp_tickets', function(Blueprint $table) {
            $table->string('id', 20)->primary();
            $table->string('user_id', 20);
            $table->string('currency_id', 20);
            $table->decimal('entry_fee', 18, 8);
            $table->unsignedSmallInteger('size'); // jugadores de la mesa (contrincantes + 1)
            $table->integer('rating'); // rating del jugador al buscar (emparejamiento)
            $table->string('ip_hash', 64)->nullable(); // anti-colusión: dos tickets con la misma red no se juntan
            $table->string('client_id', 64)->nullable(); // anti-colusión: ídem por dispositivo
            // searching → matching → matched | cancelled | expired | failed
            $table->string('status', 12)->default('searching');
            $table->string('fail_reason', 40)->nullable();
            $table->string('room_id', 20)->nullable();
            $table->string('game_id', 20)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('expires_at');
            $table->timestamp('matched_at')->nullable();
            $table->timestamp('closed_at')->nullable(); // cancelado, vencido o fallido

            // Un solo ticket abierto por jugador (parcial: PostgreSQL).
            $table->index(['status', 'currency_id', 'entry_fee', 'size', 'created_at'], 'trivia_pvp_tickets_bucket_idx');
            $table->index(['user_id', 'created_at']);
            $table->index('room_id');
        });

        \Illuminate\Support\Facades\DB::connection('pgsql_trivia')->statement(
            "CREATE UNIQUE INDEX trivia_pvp_tickets_one_open_per_user ON trivia_pvp_tickets (user_id) WHERE status IN ('searching', 'matching')",
        );
    }
};
