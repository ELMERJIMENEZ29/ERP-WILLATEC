$ErrorActionPreference='Stop'
$script=Join-Path $PSScriptRoot 'RespaldoLocal.ps1'
$source=[IO.File]::ReadAllText($script)
$name='Willatec-ERP-Local-Horario'
if(Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue){throw 'Tarea existente'}
$action=New-ScheduledTaskAction -Execute 'powershell.exe' -Argument ('-NoProfile -NonInteractive -Command "'+$source.Replace('"','\"')+'"') -WorkingDirectory (Split-Path $PSScriptRoot)
$trigger=New-ScheduledTaskTrigger -Once -At (Get-Date).AddHours(1) -RepetitionInterval (New-TimeSpan -Hours 1)
$options=New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 55)
$principal=New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType S4U -RunLevel Limited
Register-ScheduledTask -TaskName $name -Trigger $trigger -Settings $options -Action $action -Principal $principal |select TaskName,State
