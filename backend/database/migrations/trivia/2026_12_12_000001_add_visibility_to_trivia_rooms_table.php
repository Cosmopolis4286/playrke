<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Salas privadas: una sala "private" no aparece en el lobby y solo se entra
 * con su código de acceso (el enlace de invitación lo lleva). Las salas
 * existentes quedan "public", sin cambio de comportamiento.
 */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_rooms', 'visibility')) {
            $schema->table('trivia_rooms', function(Blueprint $table) {
                $table->dropIndex(['visibility', 'status']);
                $table->dropColumn('visibility');
            });
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_rooms', 'visibility')) {
            return;
        }

        $schema->table('trivia_rooms', function(Blueprint $table) {
            $table->string('visibility', 10)->default('public')->after('status');
            // El lobby filtra por visibilidad y estado.
            $table->index(['visibility', 'status']);
        });
    }
};
