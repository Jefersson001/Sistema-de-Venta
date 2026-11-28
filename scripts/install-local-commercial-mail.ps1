param([switch]$Remove,[switch]$Status)
$ErrorActionPreference = 'Stop'
$projectPath = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$phpPath = Join-Path (Split-Path (Split-Path $projectPath -Parent) -Parent) 'php\php.exe'
if (-not (Test-Path -LiteralPath $phpPath)) { throw 'No se encontró PHP de XAMPP junto al proyecto.' }
$processorPath = Join-Path $projectPath 'php\process-commercial-mail.php'
$hashProvider = [System.Security.Cryptography.SHA256]::Create()
try { $taskSuffix = ([BitConverter]::ToString($hashProvider.ComputeHash([Text.Encoding]::UTF8.GetBytes($projectPath)))).Replace('-','').Substring(0,10) } finally { $hashProvider.Dispose() }
$taskName = 'Konta-Correo-Local-' + $taskSuffix
if ($Status) {
    $registeredTask = Get-ScheduledTask -TaskName $taskName
    $taskInfo = Get-ScheduledTaskInfo -TaskName $taskName
    Write-Output ([pscustomobject]@{TaskName=$registeredTask.TaskName;State=[string]$registeredTask.State;LastRunTime=[string]$taskInfo.LastRunTime;LastTaskResult=$taskInfo.LastTaskResult;NextRunTime=[string]$taskInfo.NextRunTime} | ConvertTo-Json -Compress)
    exit
}
if ($Remove) { Unregister-ScheduledTask -TaskName $taskName -Confirm:$false -ErrorAction SilentlyContinue; Write-Output 'Procesador local desinstalado.'; exit }
$action = New-ScheduledTaskAction -Execute $phpPath -Argument ('"' + $processorPath + '" --quiet') -WorkingDirectory $projectPath
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
$principal = New-ScheduledTaskPrincipal -UserId ([System.Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 3) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$task = New-ScheduledTask -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Description 'Procesa la cola de correo del portal local de Konta cada minuto, sin abrir ventanas.'
Register-ScheduledTask -TaskName $taskName -InputObject $task -Force | Out-Null
Write-Output ('Procesador local instalado: ' + $taskName)
