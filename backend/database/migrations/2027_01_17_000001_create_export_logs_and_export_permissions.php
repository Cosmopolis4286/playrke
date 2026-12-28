<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/*
 * Registro de exportaciones (quién, qué, cuántas filas, cuánto tardó; sin los datos ni los valores de los filtros)
 * y permisos *.export separados de *.view. Producción no corre seeders (deploy.sh solo ejecuta migrate), así que los
 * permisos nuevos se conceden aquí a quien ya tenía el .view correspondiente (por rol o directo): nadie pierde el
 * export que hoy tiene; a partir de ahora se puede quitar sin quitar la vista.
 */
return new class extends Migration
{
    private const PAIRS = [
        'users.view' => 'users.export',
        'wallet.movements.view' => 'wallet.movements.export',
        'commerces.view' => 'commerces.export',
    ];

    public function down() : void
    {
        Schema::dropIfExists('export_logs');

        foreach (self::PAIRS as $export) {
            Permission::where('name', $export)->where('guard_name', 'web')->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function up() : void
    {
        if (! Schema::hasTable('export_logs')) {
            Schema::create('export_logs', function(Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('type', 60);
                $table->string('format', 8)->default('csv');
                $table->string('status', 12)->comment('queued | running | completed | truncated | failed');
                $table->unsignedInteger('row_count')->default(0);
                $table->unsignedInteger('duration_ms')->default(0);
                $table->json('filter_keys')->nullable()->comment('Solo los nombres de los filtros usados, nunca sus valores');
                $table->json('payload')->nullable()->comment('Filtros de un export en cola; se borra al terminar');
                $table->string('file_path', 255)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->string('error', 255)->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->timestamp('finished_at')->nullable();

                $table->index('created_at', 'idx_export_logs_created');
                $table->index(['type', 'status', 'created_at'], 'idx_export_logs_lookup');
                $table->index(['user_id', 'created_at'], 'idx_export_logs_user');
            });
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PAIRS as $view => $export) {
            $viewPermission = Permission::where('name', $view)->where('guard_name', 'web')->first();
            $exportPermission = Permission::firstOrCreate(['name' => $export, 'guard_name' => 'web']);

            if (! $viewPermission) {
                continue;
            }

            foreach (Role::permission($viewPermission)->get() as $role) {
                $role->givePermissionTo($exportPermission);
            }

            // Concesiones directas a una persona (model_has_permissions).
            $direct = DB::table('model_has_permissions')->where('permission_id', $viewPermission->id)->get();
            foreach ($direct as $row) {
                $exists = DB::table('model_has_permissions')->where(['permission_id' => $exportPermission->id, 'model_id' => $row->model_id, 'model_type' => $row->model_type])->exists();
                if (! $exists) {
                    DB::table('model_has_permissions')->insert(['permission_id' => $exportPermission->id, 'model_id' => $row->model_id, 'model_type' => $row->model_type]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
