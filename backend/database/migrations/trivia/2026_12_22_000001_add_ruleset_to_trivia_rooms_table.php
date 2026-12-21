<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Conjunto de reglas de la sala: 'classic' (Trivia tradicional, por defecto) o
 * 'battle' (Trivia Battle). Es ortogonal a game_mode_id, que describe solo la
 * estructura de equipos. Las salas existentes quedan 'classic'.
 */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_rooms', 'ruleset')) {
            $schema->table('trivia_rooms', function(Blueprint $table) {
                $table->dropIndex(['ruleset', 'status']);
                $table->dropColumn('ruleset');
            });
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_rooms', 'ruleset')) {
            return;
        }

        $schema->table('trivia_rooms', function(Blueprint $table) {
            $table->string('ruleset', 20)->default('classic')->after('visibility');
            $table->index(['ruleset', 'status']);
        });
    }
};
