<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class DesarrolloLocalSeeder extends Seeder
{
    private function validarDestino(): void
    {
        $db = DB::connection();
        if (! app()->environment('local') || app()->configurationIsCached() || ! app()->runningInConsole()
            || $db->getName() !== 'pgsql' || $db->getConfig('host') !== '127.0.0.1'
            || (int) $db->getConfig('port') !== 5432 || $db->getDatabaseName() !== 'erp_willatec'
            || ! $this->command || $db->getConfig('username') !== 'erp_dev'
            || ! function_exists('ensureRolePermissionsCatalog')) {
            throw new \RuntimeException('Solo se permite la recuperación local interactiva sin caché.');
        }
        $identity = $db->selectOne("SELECT current_user AS usuario, current_database() AS nombre, inet_server_port() AS puerto, host(inet_server_addr()) AS host");
        if ($identity->usuario !== 'erp_dev' || $identity->nombre !== 'erp_willatec' || (int) $identity->puerto !== 5432 || $identity->host !== '127.0.0.1') {
            throw new \RuntimeException('Destino de desarrollo incorrecto.');
        }

    }

    private function catalogos(): void
    {
        if (Role::where('guard_name', 'web')->where('name', 'licitaciones')->exists()) {
            throw new \RuntimeException('Revisar rol plural antes de continuar.');
        }
        $this->call([RoleSeeder::class, LicitacionSeeder::class]);
        ensureRolePermissionsCatalog();
        $this->call(ConsolidateRolePermissionsSeeder::class);
        foreach (range(2, 10) as $version) {
            $this->call(__NAMESPACE__.'\\ConsolidateRolePermissionsV'.$version.'Seeder');
        }
        $this->call([CapacitacionPermissionSeeder::class, MonedaSeeder::class, CategoriaSeeder::class, TipoClienteSeeder::class]);
        foreach (['EstadoCotizacion', 'EstadoCotizacionItem', 'Plataforma', 'Plantilla'] as $model) {
            if (('App\\Models\\'.$model)::query()->doesntExist()) {
                $this->call(__NAMESPACE__.'\\'.$model.'Seeder');
            }
        }
    }

    public function run(): void
    {
        $this->validarDestino();
        if (getenv('ERP_LOCAL_CATALOGOS') === '1') {
            DB::transaction(fn () => $this->catalogos());
            return;
        }
        if (! stream_isatty(STDIN) || $this->command->option('no-interaction')) {
            throw new \RuntimeException('Se requiere consola interactiva para las cuentas.');
        }
        config(['mail.default' => 'array', 'contabilidad.enviar_correos' => false, 'contabilidad.cheques_enviar_correos' => false]);
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $accounts = [];
        $hashes = [];
        foreach (['superadmin', 'admin', 'contabilidad', 'ventas', 'licitacion', 'logistica'] as $role) {
            $email = strtolower(trim((string) $this->command->ask("Correo local de {$role}")));
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! str_ends_with($email, '@willatec.com')
                || in_array($email, $accounts, true)) {
                throw new \RuntimeException('Correo local inválido o repetido.');
            }
            $accounts[$role] = $email;
            if ($existing = User::where('email', $email)->first()) {
                if (! $existing->activo || ! $existing->hasExactRoles([$role]) || $existing->permissions()->exists()) {
                    throw new \RuntimeException("Conflicto de acceso para {$role}.");
                }
            } else {
                $secret = $this->command->secret("Contraseña local para {$role}", false);
                if (! is_string($secret) || ! str_starts_with($secret, '$') || strlen($secret) < 2) {
                    throw new \RuntimeException('Contraseña inválida. Conserva el signo $ inicial.');
                }
                $repeat = $this->command->secret("Repite la clave de {$role}", false);
                if (! is_string($repeat) || ! hash_equals($secret, $repeat)) {
                    throw new \RuntimeException('Las claves no coinciden.');
                }
                unset($repeat);
                $hashes[$role] = Hash::make($secret);
                if (! Hash::check($secret, $hashes[$role])) {
                    throw new \RuntimeException('No se pudo verificar el hash local.');
                }
                unset($secret);
            }
        }

        DB::transaction(function () use ($accounts, $hashes) {
            DB::statement('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
            $this->catalogos();
            foreach ($accounts as $name => $email) {
                $role = Role::findByName($name, 'web');
                [$nombres, $apellidos] = array_pad(array_map('ucfirst', explode('.', explode('@', $email)[0], 2)), 2, 'Local');
                $user = User::where('email', $email)->first();
                if (! $user) {
                    $user = User::create(compact('email', 'nombres', 'apellidos') + [
                        'password' => $hashes[$name], 'activo' => true, 'requires_password_change' => false,
                    ]);
                    $user->assignRole($role);
                } elseif (! $user->activo || ! $user->hasExactRoles([$name]) || $user->permissions()->exists()) {
                    throw new \RuntimeException("Revisar cuenta existente de {$name}. Se canceló la operación.");
                }
                $user->profile()->firstOrCreate([]);
                $user->refresh();
                if (! $user->hasExactRoles([$name], 'web') || ! $user->activo || $user->profile()->count() !== 1
                    || $user->getAllPermissions()->isEmpty()
                    || $user->getAllPermissions()->pluck('id')->sort()->values()->all() !== $role->permissions()->pluck('permissions.id')->sort()->values()->all()
                    || (isset($hashes[$name]) && ! hash_equals($hashes[$name], $user->getAuthPassword()))) {
                    throw new \RuntimeException("Error al validar el perfil o permisos de {$name}.");
                }
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
