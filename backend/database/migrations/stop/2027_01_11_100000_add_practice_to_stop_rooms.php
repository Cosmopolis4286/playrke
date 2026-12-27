<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Modo práctica: una sala privada de un solo humano contra bots. No cuenta para estadísticas, ranking ni señales
 * anti-trampa, ni sale en el lobby ni se puede mirar.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('stop_rooms', function(Blueprint $table) {
            $table->dropColumn(['is_practice', 'bot_level']);
        });
    }

    public function up() : void
    {
        Schema::table('stop_rooms', function(Blueprint $table) {
            $table->boolean('is_practice')->default(false)->after('hard_letters');
            $table->string('bot_level', 10)->nullable()->after('is_practice'); // easy | normal | hard
        });
    }
};
