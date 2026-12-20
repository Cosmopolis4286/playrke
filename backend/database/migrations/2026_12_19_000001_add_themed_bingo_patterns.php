<?php

declare(strict_types=1);

use Database\Seeders\BingoPatternSeeder;
use Illuminate\Database\Migrations\Migration;

/*
 * Patrones temáticos de sistema (ESQUINAS, MARCO, X, T, L, CRUZ, DIAMANTE).
 * Producción no vuelve a correr los seeders, así que la migración aplica el
 * mismo seeder (idempotente: updateOrCreate por num_id con user_id NULL).
 */
return new class extends Migration
{
    public function down() : void
    {
        // Sin reversa: los patrones pueden estar ya usados por rondas.
    }

    public function up() : void
    {
        (new BingoPatternSeeder)->run();
    }
};
