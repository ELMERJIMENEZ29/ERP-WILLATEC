$ErrorActionPreference='Stop'
$root=Join-Path $env:LOCALAPPDATA 'Willatec\testing'
$data=Join-Path $root 'data'
if ((Get-Content "$data\PG_VERSION" -Raw).Trim() -ne '18') {throw 'Versión incorrecta'}
$ctl='C:\Program Files\PostgreSQL\18\bin\pg_ctl.exe'
& $ctl status -D $data
if ($LASTEXITCODE -eq 3) {
    & $ctl start -D $data -l "$root\server.log" -w -t 20
}
if ($LASTEXITCODE) {throw 'No se pudo iniciar PostgreSQL de testing'}
