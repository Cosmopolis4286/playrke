<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Juego responsable en Trivia. Los límites de gasto y la autoexclusión del jugador (player_gaming_limits,
 * los mismos de Bingo) ahora también frenan las inscripciones de pago. Este cambio anota cada inscripción
 * frenada (trivia_blocked_joins) para medir la eficacia de los controles. El gasto del periodo sale de
 * trivia_participants.paid_amount_usd, que existía desde el inicio pero no se llenaba: ahora se guarda lo
 * pagado en USD con la tasa del momento (las inscripciones anteriores quedan en 0).
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::connection('pgsql_trivia')->dropIfExists('trivia_blocked_joins');
    }

    public function up() : void
    {
        $schema = Schema::connection('pgsql_trivia');

        if (! $schema->hasTable('trivia_blocked_joins')) {
            $schema->create('trivia_blocked_joins', function(Blueprint $t) {
                $t->string('id', 20)->primary();
                $t->string('room_id', 20);
                $t->string('user_id', 20);
                $t->string('reason', 20);                 // self_excluded | limit_exceeded
                $t->string('period', 10)->nullable();     // daily | weekly | monthly (solo limit_exceeded)
                $t->decimal('amount_usd', 14, 4)->nullable();
                $t->timestamp('created_at')->useCurrent();

                $t->index('created_at');
                $t->index(['user_id', 'created_at']);
            });
        }
    }
};
