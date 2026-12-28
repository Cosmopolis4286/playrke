<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Índices para las búsquedas por prefijo de los listados de administración (ver config/search.php):
 * users.phone_number, commerces.name y wallet_movements.id_suffix (id % 10^8, columna calculada virtual: el soporte
 * busca por los últimos 8 dígitos del movimiento). Idempotente. En tablas grandes, crear los índices fuera de hora punta.
 */
return new class extends Migration
{
    public function down() : void
    {
        if (Schema::hasColumn('wallet_movements', 'id_suffix')) {
            Schema::table('wallet_movements', function(Blueprint $table) {
                $table->dropIndex('idx_wallet_movements_id_suffix');
                $table->dropColumn('id_suffix');
            });
        }
        if (Schema::hasIndex('commerces', 'idx_commerces_name')) {
            Schema::table('commerces', fn (Blueprint $t) => $t->dropIndex('idx_commerces_name'));
        }
        if (Schema::hasIndex('users', 'idx_users_phone_number')) {
            Schema::table('users', fn (Blueprint $t) => $t->dropIndex('idx_users_phone_number'));
        }
    }

    public function up() : void
    {
        if (! Schema::hasIndex('users', 'idx_users_phone_number')) {
            Schema::table('users', fn (Blueprint $t) => $t->index('phone_number', 'idx_users_phone_number'));
        }

        if (! Schema::hasIndex('commerces', 'idx_commerces_name')) {
            Schema::table('commerces', fn (Blueprint $t) => $t->index('name', 'idx_commerces_name'));
        }

        if (! Schema::hasColumn('wallet_movements', 'id_suffix')) {
            Schema::table('wallet_movements', function(Blueprint $table) {
                $table->unsignedInteger('id_suffix')->nullable()->virtualAs('id % 100000000');
                $table->index('id_suffix', 'idx_wallet_movements_id_suffix');
            });
        }
    }
};
