<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Regla de entrega del jackpot progresivo.
 *
 * Hasta ahora el pozo solo acumulaba (ver JackpotLedgerService::contribute).
 * award_max_balls es el máximo de bolas con el que hay que llenar el cartón
 * (full house) para llevarse el pozo. NULL = el tipo no se entrega
 * automáticamente (comportamiento anterior): activarlo es una decisión del admin.
 */
return new class extends Migration
{
    public function down() : void
    {
        if (Schema::hasColumn('jackpot_types', 'award_max_balls')) {
            Schema::table('jackpot_types', fn (Blueprint $table) => $table->dropColumn('award_max_balls'));
        }
    }

    public function up() : void
    {
        if (! Schema::hasColumn('jackpot_types', 'award_max_balls')) {
            Schema::table('jackpot_types', function(Blueprint $table) {
                $table->unsignedSmallInteger('award_max_balls')->nullable()
                    ->comment('Bolas máximas para ganar el pozo con cartón lleno; NULL = no se entrega');
            });
        }
    }
};
