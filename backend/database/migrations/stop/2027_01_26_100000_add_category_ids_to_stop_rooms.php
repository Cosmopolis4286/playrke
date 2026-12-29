<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Categorías elegidas por el anfitrión al crear la sala. Null = se sortean entre todas las activas (como hasta ahora).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('stop_rooms', function(Blueprint $table) {
            $table->dropColumn('category_ids');
        });
    }

    public function up() : void
    {
        Schema::table('stop_rooms', function(Blueprint $table) {
            $table->json('category_ids')->nullable()->after('hard_letters');
        });
    }
};
