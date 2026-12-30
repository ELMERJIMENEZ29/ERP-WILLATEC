$ErrorActionPreference='Stop'
$script=Join-Path $PSScriptRoot 'RespaldoLocal.ps1'
$source=[IO.File]::ReadAllText($script)
$file=& ([scriptblock]::Create($source))
$file
if(!$file -or (Get-FileHash $file).Hash -ne (Get-Content "$file.sha256" -First 1)){throw 'respaldo'}
$env:PGPASSFILE=Join-Path $env:LOCALAPPDATA 'Willatec\backups\pgpass.conf'
$expected=& 'C:\Program Files\PostgreSQL\18\bin\psql.exe' -X -h 127.0.0.1 -p 5432 -U erp_backup -d erp_willatec -w -At -c "select (select count(*) from migrations),(select count(*) from users),(select count(*) from roles),(select count(*) from permissions),(select count(*) from pg_constraint where contype='f' and not convalidated)"
if($LASTEXITCODE -or !$expected){throw 'lectura'}
$base=Join-Path $env:LOCALAPPDATA 'Willatec'
$root=Join-Path $base ('restore_'+[guid]::NewGuid().ToString('N'))
$bin='C:\Program Files\PostgreSQL\18\bin'
mkdir $root |out-null
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
icacls $root /inheritance:r /grant:r ('*'+$sid+':(OI)(CI)F') |out-null
if($LASTEXITCODE){throw 'ACL'}
$data="$root\data"
$bytes=New-Object byte[] 32
[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$env:PGPASSWORD=[Convert]::ToBase64String($bytes)
[IO.File]::WriteAllText("$root\restore.key",$env:PGPASSWORD)
& "$bin\initdb.exe" -D $data -U restore_owner --pwfile="$root\restore.key" --auth=scram-sha-256 --locale=C -E UTF8 |out-null
if($LASTEXITCODE){throw 'initdb'}
Add-Content "$data\postgresql.conf" @("listen_addresses='127.0.0.1'","port=55433") -Encoding ascii
& "$bin\pg_ctl.exe" start -D $data -l "$root\log.txt" -w
if($LASTEXITCODE){throw 'pg_ctl'}
try {
function restoreQuery($db,$sql){& "$bin\psql.exe" -h 127.0.0.1 -p 55433 -U restore_owner -d $db -X -w -At -v ON_ERROR_STOP=1 -c $sql
if($LASTEXITCODE){throw 'restore query'}}
if((restoreQuery postgres "select current_user,inet_server_port(),current_database()") -ne 'restore_owner|55433|postgres'){throw 'identidad'}
restoreQuery postgres 'create database erp_willatec_restore template template0'
if((restoreQuery erp_willatec_restore "select current_database(),inet_server_port(),(select count(*) from pg_tables where schemaname='public')") -ne 'erp_willatec_restore|55433|0'){throw 'destino'}
& "$bin\pg_restore.exe" -w -h 127.0.0.1 -p 55433 -U restore_owner -d erp_willatec_restore --no-owner --no-privileges --single-transaction --exit-on-error $file
if($LASTEXITCODE){throw 'restore'}
$counts=restoreQuery erp_willatec_restore "select (select count(*) from migrations),(select count(*) from users),(select count(*) from roles),(select count(*) from permissions),(select count(*) from pg_constraint where contype='f' and not convalidated)"
$counts
if($counts -ne $expected){throw 'conteos'}
Set-Content "$base\backups\restore.ok" (Get-FileHash $file).Hash
}finally{& "$bin\pg_ctl.exe" stop -D $data -m fast -w}
