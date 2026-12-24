<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Idioma por sala y por palabra: cada idioma tiene su propio diccionario
 * (la letra inicial depende del idioma, así que una traducción no sirve para validar).
 * Lo existente era inglés, de ahí el default 'en'.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('stop_words', function(Blueprint $t) {
            $t->unique(['category_id', 'word']);
            $t->index(['category_id', 'letter']);
            $t->dropUnique(['category_id', 'locale', 'word']);
            $t->dropIndex(['category_id', 'locale', 'letter']);
            $t->dropColumn('locale');
        });
        Schema::table('stop_rooms', fn (Blueprint $t) => $t->dropColumn('locale'));
    }

    public function up() : void
    {
        Schema::table('stop_rooms', fn (Blueprint $t) => $t->string('locale', 5)->default('en')->after('title'));

        Schema::table('stop_words', function(Blueprint $t) {
            $t->string('locale', 5)->default('en')->after('category_id');
            // Primero los índices nuevos: MySQL necesita siempre uno que cubra la clave foránea.
            $t->unique(['category_id', 'locale', 'word']);
            $t->index(['category_id', 'locale', 'letter']);
            $t->dropUnique(['category_id', 'word']);
            $t->dropIndex(['category_id', 'letter']);
        });
    }
};
