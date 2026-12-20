<?php

declare(strict_types=1);

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/*
 * Migración de datos (no seeder: producción solo corre `migrate --force`).
 * Crea external-players.regenerate-link: permite regenerar el enlace de los
 * propios compradores externos. Se crea SIN asignarlo a ningún rol:
 *  - quien ya tiene external-players.manage (admin, comercio, agencia) no lo
 *    necesita;
 *  - al vendedor se le delega por vendedor (grant específico, con
 *    vencimiento opcional) desde el panel de jugadores externos, o a todo el
 *    rol desde la matriz de permisos.
 * Idempotente.
 */
return new class extends Migration
{
    private const PERMISSION = 'external-players.regenerate-link';

    public function down() : void
    {
        Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function up() : void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::firstOrCreate(
            ['name' => self::PERMISSION, 'guard_name' => 'web'],
            ['description' => 'Regenerar el enlace de sus propios jugadores externos'],
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
