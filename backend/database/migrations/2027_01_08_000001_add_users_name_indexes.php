<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Búsqueda de usuarios por prefijo (autocompletar del panel): username y email ya tienen índice; sin índice en
 * first_name / last_name la consulta con OR recorría toda la tabla aunque las otras columnas sí lo usaran.
 */
return new class extends Migration
{
    public function down() : void
    {
        foreach (['users_first_name_index', 'users_last_name_index'] as $name) {
            if (Schema::hasIndex('users', $name)) {
                Schema::table('users', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }

    public function up() : void
    {
        if (! Schema::hasIndex('users', 'users_first_name_index')) {
            Schema::table('users', fn (Blueprint $table) => $table->index('first_name', 'users_first_name_index'));
        }
        if (! Schema::hasIndex('users', 'users_last_name_index')) {
            Schema::table('users', fn (Blueprint $table) => $table->index('last_name', 'users_last_name_index'));
        }
    }
};
