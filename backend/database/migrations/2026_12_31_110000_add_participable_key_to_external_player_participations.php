<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * `participable_id` es JSON, así que toda consulta por cartón se escribía
 * `JSON_UNQUOTE(participable_id) = ...`: una expresión sin índice. Cada venta de Bingo (dos veces: guarda de
 * capacidad y reconstrucción de métricas, ambas con la fila de la sala bloqueada) recorría TODAS las
 * participaciones de la plataforma. Medido con 200 000 participaciones: ~940 ms por consulta contra ~5 ms
 * con esta columna generada e indexada, y el coste ya no crece con el historial de otras salas.
 *
 * VIRTUAL: no ocupa espacio en la fila; solo el índice guarda el valor. No hay que escribirla: se deriva sola.
 */
return new class extends Migration
{
    public function down() : void
    {
        if (Schema::hasColumn('external_player_participations', 'participable_key')) {
            Schema::table('external_player_participations', function(Blueprint $table) {
                $table->dropIndex('idx_participable_key');
                $table->dropColumn('participable_key');
            });
        }
    }

    public function up() : void
    {
        if (Schema::hasColumn('external_player_participations', 'participable_key')) {
            return;
        }

        DB::statement('ALTER TABLE external_player_participations
            ADD COLUMN participable_key VARCHAR(40) GENERATED ALWAYS AS (JSON_UNQUOTE(participable_id)) VIRTUAL,
            ADD INDEX idx_participable_key (participable_key)');
    }
};
