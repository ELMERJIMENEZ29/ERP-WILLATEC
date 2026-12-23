<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $contabilidad = Role::findOrCreate('contabilidad', 'web');

        foreach ([
            'contabilidad.comprobantes',
            'contabilidad.cxp',
            'contabilidad.cxp.pagos',
            'contabilidad.cxc',
            'contabilidad.alertas',
        ] as $nombre) {
            $contabilidad->givePermissionTo(Permission::findOrCreate($nombre, 'web'));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve grants that could have existed before this migration.
    }
};
