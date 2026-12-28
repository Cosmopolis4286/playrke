<?php

use App\Models\UserLevel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * user_levels nunca tuvo índice único por usuario (el ->unique() de la migración original se aplicó a la
 * definición de la FK, no a la columna). Como las filas se crean al primer grant de XP, dos grants sobre la
 * misma instancia de User creaban dos filas y el XP quedaba repartido. Aquí se fusionan los duplicados
 * (cada grant se sumó a exactamente una fila, así que la suma es el total real) y se añade el índice.
 */
return new class extends Migration
{
    public function down() : void
    {
        // La FK necesita un índice sobre user_id: se crea uno normal antes de quitar el único.
        Schema::table('user_levels', function(Blueprint $table) {
            $table->index('user_id', 'idx_user_levels_user');
        });
        Schema::table('user_levels', function(Blueprint $table) {
            $table->dropUnique('uniq_user_levels_user');
        });
    }

    public function up() : void
    {
        $dupes = DB::table('user_levels')->select('user_id')->groupBy('user_id')->havingRaw('COUNT(*) > 1')->pluck('user_id');

        foreach ($dupes as $userId) {
            DB::transaction(function() use ($userId) {
                $rows = DB::table('user_levels')->where('user_id', $userId)->orderBy('created_at')->orderBy('id')->get();
                $keep = $rows->first();

                DB::table('user_levels')->where('id', $keep->id)->update(['total_xp' => (int) $rows->sum('total_xp')]);
                DB::table('user_levels')->where('user_id', $userId)->where('id', '!=', $keep->id)->delete();

                UserLevel::find($keep->id)?->recalculateLevel();
            });
        }

        Schema::table('user_levels', function(Blueprint $table) {
            $table->unique('user_id', 'uniq_user_levels_user');
        });
    }
};
