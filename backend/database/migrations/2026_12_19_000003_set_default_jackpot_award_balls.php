<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Activa la entrega del jackpot de Bingo con 45 bolas (decisión del negocio):
 * quien llene el cartón de 75 en 45 bolas o menos se lleva el pozo.
 *
 * Solo toca tipos de jackpot de Bingo que aún no tienen regla (NULL): nunca pisa
 * un valor que un admin ya haya fijado. Se puede desactivar o cambiar desde el
 * formulario del tipo de jackpot.
 */
return new class extends Migration
{
    public const DEFAULT_BALLS = 45;

    public function down() : void
    {
        // Sin reversa: no se puede distinguir un 45 puesto por esta migración de uno de un admin.
    }

    public function up() : void
    {
        DB::table('jackpot_types')
            ->whereNull('award_max_balls')
            ->whereIn('game_id', DB::table('games')->whereRaw('LOWER(name) = ?', ['bingo'])->select('id'))
            ->update(['award_max_balls' => self::DEFAULT_BALLS]);
    }
};
