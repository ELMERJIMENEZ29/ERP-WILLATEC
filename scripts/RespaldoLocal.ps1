$ErrorActionPreference = 'Stop'
$bin = 'C:\Program Files\PostgreSQL\18\bin'
$folder = Join-Path $env:LOCALAPPDATA 'Willatec\backups'
$env:PGPASSFILE = Join-Path $folder 'pgpass.conf'
if (!(Test-Path $env:PGPASSFILE)) { throw 'Falta pgpass.conf privado' }
foreach ($var in 'PGPASSWORD','PGSERVICE','PGSERVICEFILE','PGHOSTADDR','PGOPTIONS') {
    [Environment]::SetEnvironmentVariable($var,$null,'Process')
}
$mutex = New-Object System.Threading.Mutex($false,'Global\WillatecDevBackup')
try { $locked = $mutex.WaitOne(0) } catch [System.Threading.AbandonedMutexException] { $locked = $true }
if (!$locked) { throw 'Respaldo en curso' }
try {
$file = Join-Path $folder ('erp_willatec_' + (Get-Date -Format 'yyyyMMdd_HHmmss_fff') + '.dump')
if (Test-Path "$file.partial") { throw 'Destino ocupado' }
& "$bin\pg_dump.exe" -w -h 127.0.0.1 -p 5432 -U erp_backup -Fc -Z 6 --no-owner --no-privileges -f "$file.partial" erp_willatec
if ($LASTEXITCODE) { throw 'Falló pg_dump' }
& "$bin\pg_restore.exe" --list "$file.partial" | Out-Null
if ($LASTEXITCODE) { throw 'Índice ilegible' }
$hash = (Get-FileHash "$file.partial" -Algorithm SHA256).Hash
Move-Item -LiteralPath "$file.partial" -Destination $file
Set-Content "$file.sha256" $hash -Encoding ascii
Write-Output $file

if ((Get-FileHash $file -Algorithm SHA256).Hash -ne (Get-Content "$file.sha256" -First 1)) { throw 'SHA256' }
# Solo rotar copias propias verificadas tras una restauración validada.
if (Test-Path "$folder\restore.ok") {
    $now = Get-Date
    $seen = @{}
    Get-ChildItem $folder -File -Filter 'erp_willatec_*.dump' | Where-Object { $_.Name -match '^erp_willatec_\d{8}_\d{6}_\d{3}\.dump$' } | Sort-Object LastWriteTime -Descending | ForEach-Object {
        $date=$_.LastWriteTime
        $age=$now-$date
        $path=$_.FullName
        $week=$date.Date.AddDays(-(([int]$date.DayOfWeek+6)%7))
        $keep=$age.TotalHours -le 48
        foreach($bucket in @(
            $(if($age.TotalDays -le 14){$date.ToString('yyyyMMdd')}),
            $(if($age.TotalDays -le 56){'W'+$week.ToString('yyyyMMdd')}),
            $(if($date -ge $now.AddMonths(-6)){$date.ToString('yyyyMM')})
        )){
            if($bucket -and !$seen[$bucket]){$keep=$true;$seen[$bucket]=$true}
        }
        if(!$keep -and (Test-Path "$path.sha256") -and ((Get-FileHash $path).Hash -eq (Get-Content "$path.sha256" -First 1))){
            & "$bin\pg_restore.exe" --list $path | Out-Null
            if(!$LASTEXITCODE){
                Remove-Item -LiteralPath $path
                Remove-Item -LiteralPath "$path.sha256"
            }
        }
    }
}
} finally { $mutex.ReleaseMutex(); $mutex.Dispose() }