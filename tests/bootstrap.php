<?php

require_once __DIR__.'/../vendor/autoload.php';

if (! is_file(__DIR__.'/../.env.testing') || is_file(__DIR__.'/../bootstrap/cache/config.php')
    || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql_testing'
    || getenv('DB_DATABASE') !== 'erp_willatec_testing' || (string) getenv('DB_URL') !== '') {
    throw new RuntimeException('Pruebas bloqueadas. Revisa .env.testing, phpunit.xml y la caché de configuración.');
}

foreach (['DB_HOST' => '127.0.0.1', 'DB_PORT' => '55432', 'DB_USERNAME' => 'erp_willatec_test',
    'DB_PASSWORD' => '', 'DB_SOCKET' => '', 'DATABASE_URL' => '', 'DB_HOSTADDR' => '',
    'PGHOSTADDR' => '', 'PGSERVICE' => '', 'PGOPTIONS' => '', 'PGPASSWORD' => ''] as $name => $expected) {
    $value = getenv($name);
    if ($value !== false && $value !== $expected) {
        throw new RuntimeException("Pruebas bloqueadas: variable incompatible {$name}.");
    }
}

define('WILLATEC_TEST_RUN', true);
foreach (['APP_CONFIG_CACHE' => 'bootstrap/cache/config.testing.php', 'CONTABILIDAD_ENVIAR_CORREOS' => 'false', 'CONTABILIDAD_CHEQUES_ENVIAR_CORREOS' => 'false',
    'DB_PASSWORD' => '', 'DB_USERNAME' => 'erp_willatec_test', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55432'] as $key => $value) {
    putenv($key.'='.$value);
    $_SERVER[$key] = $_ENV[$key] = $value;
}
