<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = [
            'contabilidad',
            'contabilidad.comprobantes',
            'contabilidad.cxp',
            'contabilidad.cxp.pagos',
            'contabilidad.cxc',
            'contabilidad.cheques',
            'contabilidad.bancos',
            'contabilidad.alertas',
        ];

        foreach (['admin', 'contabilidad'] as $name) {
            $role = Role::findOrCreate($name, 'web');
            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Los permisos anteriores pueden haber sido asignados manualmente.
    }
};
