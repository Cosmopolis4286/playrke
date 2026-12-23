<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up() : void
    {
        if (Schema::hasTable('bingo_room_stats') && ! Schema::hasColumn('bingo_room_stats', 'undone_balls')) {
            Schema::table('bingo_room_stats', function(Blueprint $table) {
                $table->unsignedInteger('undone_balls')->nullable()->comment('Bolas que el presentador deshizo (se equivocó al cantarlas)');
            });
        }
    }

    public function down() : void
    {
        if (Schema::hasColumn('bingo_room_stats', 'undone_balls')) {
            Schema::table('bingo_room_stats', function(Blueprint $table) {
                $table->dropColumn('undone_balls');
            });
        }
    }
};
