<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class CapacitacionPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = collect([
            'capacitacion.ver', 'capacitacion.crear', 'capacitacion.editar', 'capacitacion.eliminar',
        ])->map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

        foreach (['superadmin', 'ventas'] as $roleName) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            $role?->givePermissionTo($permissions);
        }

        foreach (['admin', 'logistica', 'licitacion', 'licitaciones', 'contabilidad'] as $roleName) {
            $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();
            $role?->givePermissionTo($permissions->first());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
