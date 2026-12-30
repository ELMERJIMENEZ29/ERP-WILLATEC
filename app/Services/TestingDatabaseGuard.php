<?php

namespace App\Services;

use Illuminate\Foundation\Application;
use RuntimeException;

final class TestingDatabaseGuard
{
    public static function check(Application $app, ?string $connection = null): void
    {
        $name = 'pgsql_testing';
        $config = $app['config'];
        $db = $config->get('database.connections.'.$name);
        if (! $app->environment('testing') || $app->configurationIsCached()
            || $config->get('database.default') !== $name || ($connection !== null && $connection !== $name)
            || array_keys($config->get('database.connections', [])) !== [$name]
            || ! empty($db['url']) || ! empty($db['read']) || ! empty($db['write'])
            || ($db['driver'] ?? null) !== 'pgsql' || $db['host'] !== '127.0.0.1'
            || (int) $db['port'] !== 55432 || $db['database'] !== 'erp_willatec_testing'
            || $db['username'] !== 'erp_willatec_test' || empty($db['password'])) {
            throw new RuntimeException('Pruebas bloqueadas: configuración de base no autorizada.');
        }

        $row = $app['db']->connection($name)->selectOne(<<<'SQL'
            SELECT count(*) AS autorizado FROM pg_roles
            WHERE rolname = current_user AND session_user = current_user
              AND current_user = 'erp_willatec_test' AND current_database() = 'erp_willatec_testing'
              AND inet_server_addr() = '127.0.0.1'::inet AND inet_server_port() = 55432
              AND current_schema() = 'public' AND NOT rolsuper AND NOT rolcreatedb
              AND NOT rolcreaterole AND NOT rolreplication AND NOT rolbypassrls
              AND NOT EXISTS (SELECT 1 FROM pg_auth_members WHERE member = pg_roles.oid)
            SQL);
        if ((int) $row->autorizado !== 1) {
            throw new RuntimeException('Pruebas bloqueadas: identidad PostgreSQL no autorizada.');
        }
    }
}
