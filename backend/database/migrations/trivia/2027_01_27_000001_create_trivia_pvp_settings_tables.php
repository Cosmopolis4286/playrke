<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Trivia PvP: parámetros editables por el administrador (pisan a config('trivia.pvp')) y el historial de sus cambios.
 * Mueven dinero, así que cada cambio guarda quién lo hizo y el antes y después.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_pvp_setting_changes');
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_pvp_settings');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasTable('trivia_pvp_settings')) {
            $schema->create('trivia_pvp_settings', function(Blueprint $table) : void {
                $table->string('key', 40)->primary();
                $table->jsonb('value');
                $table->string('updated_by', 20)->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (! $schema->hasTable('trivia_pvp_setting_changes')) {
            $schema->create('trivia_pvp_setting_changes', function(Blueprint $table) : void {
                $table->id();
                $table->string('user_id', 20)->nullable();
                $table->jsonb('before');
                $table->jsonb('after');
                $table->timestamp('created_at')->nullable();
            });
        }
    }
};
