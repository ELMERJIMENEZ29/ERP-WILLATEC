$ErrorActionPreference = 'Stop'
$backend = Split-Path $PSScriptRoot
$psql = 'C:\Program Files\PostgreSQL\18\bin\psql.exe'
$name = '2026_12_30_000001_add_conversion_pen_to_comprobantes'
$path = "database/migrations/$name.php"
Push-Location $backend
$original = @{}
try {
    if (!(Test-Path $path) -or (Test-Path 'bootstrap/cache/config.php')) { throw 'Revisa la migracion y la cache local.' }
    $vars = @{
        APP_ENV='local'; DB_CONNECTION='pgsql'; DB_HOST='127.0.0.1'; DB_PORT='5432';
        DB_DATABASE='erp_willatec'; DB_USERNAME='postgres'; DB_URL=''; DB_PASSWORD='';
        PGHOSTADDR='127.0.0.1'; PGSERVICE=''; PGOPTIONS='-c lock_timeout=3s'; PGPASSWORD='';
        CONTABILIDAD_ENVIAR_CORREOS='false'; CONTABILIDAD_CHEQUES_ENVIAR_CORREOS='false';
        MAIL_MAILER='array'; LOG_CHANNEL='null'; APP_DEBUG='false'
    }
    foreach ($key in $vars.Keys) {
        $original[$key]=[Environment]::GetEnvironmentVariable($key,'Process')
        [Environment]::SetEnvironmentVariable($key,$vars[$key],'Process')
    }
    $secret=Read-Host 'Clave local de postgres (5432)' -AsSecureString
    if (!$secret.Length) {throw 'Clave vacia'}
    $env:PGPASSWORD=[Net.NetworkCredential]::new('', $secret).Password
    $env:DB_PASSWORD=$env:PGPASSWORD
    function verificar {
        $sql="select current_database(),current_user,host(inet_server_addr()),inet_server_port(),(select count(*) from migrations where migration='$name'),(select count(*) from information_schema.columns where table_schema='public' and table_name='comprobantes' and column_name='conversion_pen' and data_type='json')"
        $estado=& $psql -X -w -h 127.0.0.1 -p 5432 -U postgres -d erp_willatec -At -v ON_ERROR_STOP=1 -c $sql
        if ($LASTEXITCODE){throw 'Error de conexion local'}
        return $estado
    }
    $destino='erp_willatec|postgres|127.0.0.1|5432'
    $antes=verificar
    if($antes -eq "$destino|1|1"){Write-Output 'Conversion ya instalada';return}
    if($antes -ne "$destino|0|0"){throw 'Destino o esquema diferente al esperado'}
    php artisan migrate --database=pgsql --path=$path --no-interaction
    if($LASTEXITCODE -or (verificar) -ne "$destino|1|1"){throw 'No se pudo verificar la migracion'}
    Write-Output 'conversion_pen verificada en desarrollo local'
} finally {
    foreach($key in $original.Keys){[Environment]::SetEnvironmentVariable($key,$original[$key],'Process')}
    if($secret){$secret.Dispose()}
    Pop-Location
}
