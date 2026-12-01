<#
.SYNOPSIS
    Instala automaticamente la tarea programada de sincronizacion biometrica ICLOCK
    en cualquier PC de establecimiento (Windows 10/11 / Server) sin depender de lanzador.vbs
    ni rutas con nombres de usuario fijos.

.EXAMPLE
    # Ejecutar en PowerShell como Administrador:
    .\scripts\install-task.ps1
    .\scripts\install-task.ps1 -IntervalMinutes 30
#>
param(
    [string]$TaskName = "ICLOCK_SubirMarcaciones",
    [int]$IntervalMinutes = 60,
    [string]$PhpPath = ""
)

$ErrorActionPreference = "Stop"

$AppDir = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path

# Resolver ruta absoluta real de php.exe (funciona en Laravel Herd, Laragon, XAMPP y PHP nativo)
if ([string]::IsNullOrWhiteSpace($PhpPath)) {
    try {
        $detected = (& php -r "echo PHP_BINARY;" 2>$null)
        if ($detected -and (Test-Path $detected.Trim())) {
            $PhpPath = $detected.Trim()
        }
    } catch {}
}

if ([string]::IsNullOrWhiteSpace($PhpPath) -or -not (Test-Path $PhpPath)) {
    throw "No se encontro php.exe automaticamente. Ejecute con -PhpPath 'C:\ruta\a\php.exe'."
}

Write-Host "Proyecto : $AppDir" -ForegroundColor Cyan
Write-Host "PHP      : $PhpPath" -ForegroundColor Cyan
Write-Host "Intervalo: cada $IntervalMinutes minutos" -ForegroundColor Cyan

# Accion directa sin ventana negra y sin lanzador.vbs
$Action = New-ScheduledTaskAction `
    -Execute $PhpPath `
    -Argument "artisan attendance:export" `
    -WorkingDirectory $AppDir

# Disparador 1: Al iniciar Windows (con espera de 30s para que arranque MySQL/red) y repetir indefinidamente
$BootTrigger = New-ScheduledTaskTrigger -AtStartup
$BootTrigger.Delay = "PT30S"
$BootTrigger.Repetition = (New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes $IntervalMinutes)).Repetition

# Disparador 2: Tambien iniciar de inmediato a la proxima marca horaria por si no se reinicia hoy
$ImmediateTrigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes $IntervalMinutes)

# Ejecutar como SYSTEM: funciona incluso si nadie inicia sesion en Windows tras un corte de luz, y 100% oculto (sin ventana)
$Principal = New-ScheduledTaskPrincipal -UserId "NT AUTHORITY\SYSTEM" -LogonType ServiceAccount -RunLevel Highest

$Settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 15)

Register-ScheduledTask `
    -TaskName $TaskName `
    -Action $Action `
    -Trigger @($BootTrigger, $ImmediateTrigger) `
    -Principal $Principal `
    -Settings $Settings `
    -Description "Sincroniza marcaciones del reloj biometrico ZKTeco hacia MySQL local y servidor central (ICLOCK API)." `
    -Force | Out-Null

Write-Host "`nTarea '$TaskName' instalada correctamente." -ForegroundColor Green
Write-Host "Prueba manual: Start-ScheduledTask -TaskName '$TaskName'" -ForegroundColor Yellow
