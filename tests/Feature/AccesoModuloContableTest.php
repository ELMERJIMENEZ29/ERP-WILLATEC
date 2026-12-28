<?php

use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

test('completa permisos contables conservando los permisos previos y la aprobacion separada', function () {
    $admin = Role::findOrCreate('admin', 'web');
    $admin->givePermissionTo(Permission::findOrCreate('usuarios', 'web'));
    $admin->givePermissionTo(Permission::findOrCreate('contabilidad.cheques', 'web'));
    Role::findOrCreate('logistica', 'web');
    $migration = require database_path('migrations/2026_12_28_000002_complete_accounting_role_permissions.php');
    $migration->up();
    $migration->up();
    expect($admin->fresh()->hasPermissionTo('usuarios'))->toBeTrue();
    foreach (['admin', 'contabilidad', 'logistica'] as $role) {
        $user = User::factory()->create();
        $user->assignRole($role);
        foreach (['contabilidad', 'contabilidad.comprobantes', 'contabilidad.cxp', 'contabilidad.cxp.pagos',
            'contabilidad.cxc', 'contabilidad.cheques', 'contabilidad.bancos', 'contabilidad.alertas'] as $key) {
            expect($user->can($key))->toBe($role !== 'logistica');
            expect(normalizeGrantedPermissions([$key]))->toBe([$key]);
        }
        expect($user->can('contabilidad.comprobantes.transferencias.aprobar'))->toBeFalse();
    }
});
