<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Sorteo verificable (compromiso + revelación): la ronda guarda el hash de una semilla secreta antes de la primera
 * ficha (draw_commitment) y la semilla al terminar (draw_seed). Cada ficha guarda con qué intento de la semilla salió
 * (pick_attempt; null = elegida a mano por el presentador o sin semilla).
 */
return new class extends Migration
{
    public function down() : void
    {
        if (Schema::hasColumn('bingo_draws', 'pick_attempt')) {
            Schema::table('bingo_draws', fn (Blueprint $t) => $t->dropColumn('pick_attempt'));
        }
        if (Schema::hasColumn('bingo_rounds', 'draw_commitment')) {
            Schema::table('bingo_rounds', fn (Blueprint $t) => $t->dropColumn(['draw_commitment', 'draw_seed']));
        }
    }

    public function up() : void
    {
        if (! Schema::hasColumn('bingo_rounds', 'draw_commitment')) {
            Schema::table('bingo_rounds', function(Blueprint $table) {
                $table->char('draw_commitment', 64)->nullable()->comment('sha256 de la semilla del sorteo, publicado antes de la primera ficha');
                $table->char('draw_seed', 64)->nullable()->comment('Semilla revelada al terminar la ronda');
            });
        }
        if (! Schema::hasColumn('bingo_draws', 'pick_attempt')) {
            Schema::table('bingo_draws', function(Blueprint $table) {
                $table->unsignedSmallInteger('pick_attempt')->nullable()->comment('Intento de la semilla con el que salió la ficha; null = a mano');
            });
        }
    }
};
