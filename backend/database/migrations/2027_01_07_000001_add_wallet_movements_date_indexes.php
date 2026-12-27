<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * El libro de movimientos solo crece y el panel lo lista por fecha:
 *  - (created_at): lista del panel sin filtros (order by created_at desc). Medido con 400 000 movimientos: 68 ms → 0,7 ms.
 *  - (status, created_at): la misma lista filtrada por estado y la cola de pendientes (más antiguo, críticos). 16,7 ms → 0,7 ms.
 *  - (status, processed_at): estadísticas de lo resuelto hoy (rango de fechas en vez de DATE(processed_at)).
 * Se crean solo si no existen: la migración se puede repetir sin error.
 */
return new class extends Migration
{
    private const INDEXES = [
        'idx_wallet_movements_created_at' => ['created_at'],
        'idx_wallet_movements_status_created' => ['status', 'created_at'],
        'idx_wallet_movements_status_processed' => ['status', 'processed_at'],
    ];

    public function down() : void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex('wallet_movements', $name)) {
                Schema::table('wallet_movements', fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }

    public function up() : void
    {
        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex('wallet_movements', $name)) {
                Schema::table('wallet_movements', fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
    }
};
