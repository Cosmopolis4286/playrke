<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Salidas de la pestaña mientras la pregunta estaba abierta (anti-trampa, señal débil para revisión humana).
 * Nulas = el cliente no lo informó (versión vieja o navegador sin la API): no cuentan como «cero salidas».
 */
return new class extends Migration
{
    protected $connection = 'pgsql_trivia';

    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');
        foreach (['blur_count', 'hidden_ms'] as $column) {
            if ($schema->hasColumn('trivia_answers', $column)) {
                $schema->table('trivia_answers', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasColumn('trivia_answers', 'blur_count')) {
            $schema->table('trivia_answers', function(Blueprint $table) {
                $table->unsignedSmallInteger('blur_count')->nullable()->comment('veces que salió de la pestaña con la pregunta abierta (null = no informado)');
                $table->unsignedInteger('hidden_ms')->nullable()->comment('ms totales con la pestaña oculta mientras la pregunta estaba abierta');
            });
        }
    }
};
