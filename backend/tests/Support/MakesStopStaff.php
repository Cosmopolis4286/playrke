<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\BaseModel;
use App\Models\Role;
use App\Models\User;

/** Usuarios admin para las pruebas de Stop: crear salas públicas, o más de las que un jugador puede, es cosa del personal. */
trait MakesStopStaff
{
    protected function stopStaff(?User $user = null) : User
    {
        $role = Role::where('name', 'admin')->where('guard_name', 'web')->first();
        if (! $role) {
            $role = new Role(['name' => 'admin', 'guard_name' => 'web', 'prefix' => 'ADMIN', 'type' => 'web', 'status' => true]);
            $role->id = (string) BaseModel::generateSnowflakeId();
            $role->save();
        }

        $user ??= User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }
}
