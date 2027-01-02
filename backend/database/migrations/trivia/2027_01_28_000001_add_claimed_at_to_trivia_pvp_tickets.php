<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Trivia PvP: cuándo se reclamó un ticket para armar su mesa (status = matching). El barrido que libera tickets atascados
 * medía desde la creación del ticket: un reto que esperó minutos se liberaba en plena preparación de su mesa y podía
 * cobrarse dos veces. Con claimed_at solo se libera lo que lleva demasiado reclamado.
 */
return new class extends Migration
{
    public function down() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if ($schema->hasColumn('trivia_pvp_tickets', 'claimed_at')) {
            $schema->table('trivia_pvp_tickets', fn (Blueprint $table) => $table->dropColumn('claimed_at'));
        }
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasColumn('trivia_pvp_tickets', 'claimed_at')) {
            $schema->table('trivia_pvp_tickets', fn (Blueprint $table) => $table->timestamp('claimed_at')->nullable());
        }
    }
};
