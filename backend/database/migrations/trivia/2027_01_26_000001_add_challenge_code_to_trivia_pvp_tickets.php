<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Trivia PvP: reto a amigos por código. Los tickets con el mismo código solo se emparejan entre sí. */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_pvp_tickets', 'challenge_code')) {
            $schema->table('trivia_pvp_tickets', function(Blueprint $table) : void {
                $table->dropIndex('trivia_pvp_tickets_challenge_idx');
                $table->dropColumn('challenge_code');
            });
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_pvp_tickets', 'challenge_code')) {
            return;
        }

        $schema->table('trivia_pvp_tickets', function(Blueprint $table) : void {
            $table->string('challenge_code', 8)->nullable();
            $table->index(['challenge_code', 'status'], 'trivia_pvp_tickets_challenge_idx');
        });
    }
};
