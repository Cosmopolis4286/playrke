<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/*
 * La agencia (subsidiary) también valida los pagos de cartones de SUS
 * vendedores: sus cartones pasan a ser jugables al aprobarlos ella.
 *  - bingo_card_payments.reviewed_by_user_id / reviewed_by_role: quién aprobó o
 *    rechazó (admin | commerce | subsidiary) — trazabilidad ahora que hay más
 *    de un revisor posible.
 *  - games.bingo.payments.review se concede también al rol subsidiary (migración
 *    de datos: producción no vuelve a correr seeders).
 * Idempotente. Definiciones base de columnas en create_bingo_card_payments_table.
 */
return new class extends Migration
{
    public function down() : void
    {
        Schema::table('bingo_card_payments', function(Blueprint $table) {
            foreach (['reviewed_by_role', 'reviewed_by_user_id'] as $column) {
                if (Schema::hasColumn('bingo_card_payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Role::where('name', 'subsidiary')->where('guard_name', 'web')->first()
            ?->revokePermissionTo('games.bingo.payments.review');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function up() : void
    {
        Schema::table('bingo_card_payments', function(Blueprint $table) {
            if (! Schema::hasColumn('bingo_card_payments', 'reviewed_by_user_id')) {
                $table->unsignedBigInteger('reviewed_by_user_id')->nullable()->after('processed_at')
                    ->comment('Usuario que aprobó o rechazó el pago');
            }
            if (! Schema::hasColumn('bingo_card_payments', 'reviewed_by_role')) {
                $table->string('reviewed_by_role', 20)->nullable()->after('reviewed_by_user_id')
                    ->comment('Rol con el que revisó: admin | commerce | subsidiary');
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::where('name', 'games.bingo.payments.review')->where('guard_name', 'web')->first();

        if ($permission) {
            Role::where('name', 'subsidiary')->where('guard_name', 'web')->first()
                ?->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
