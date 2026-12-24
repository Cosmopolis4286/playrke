<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* El diccionario base es en inglés; guarda su traducción al español para mostrarla en la revisión. */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('stop_words', fn (Blueprint $t) => $t->dropColumn('translation_es'));
        Schema::table('stop_categories', fn (Blueprint $t) => $t->dropColumn('name_es'));
    }

    public function up() : void
    {
        Schema::table('stop_categories', fn (Blueprint $t) => $t->string('name_es', 80)->nullable()->after('name'));
        Schema::table('stop_words', fn (Blueprint $t) => $t->string('translation_es', 120)->nullable()->after('word'));
    }
};
