<#
.SYNOPSIS
    One-click setup for RetailMind Windows Scheduled Tasks and daily background services.
.DESCRIPTION
    Installs and configures:
    1. RetailMind ML Scheduler (runs every 5 minutes for background forecasting & model jobs)
    2. RetailMind Daily Notifications (runs daily at 3:00 AM for the Daily Stock Brief & expiry alerts)
    3. RetailMind Shift Reminders (every minute and startup; existing email choices remain authoritative)
#>

[CmdletBinding(SupportsShouldProcess)]
param(
    [string]$PhpPath,
    [string]$PythonPath,
    [string]$ProjectRoot,
    [string]$ModelStoragePath,
    [string]$ServiceAccount = 'NT AUTHORITY\SYSTEM',
    [switch]$TestRun,
    [switch]$Force
)

$ErrorActionPreference = 'Stop'

Write-Host "========================================================" -ForegroundColor Cyan
Write-Host "   RetailMind Windows Background Services Installer     " -ForegroundColor Cyan
Write-Host "========================================================" -ForegroundColor Cyan
Write-Host ""

# 1. Resolve project root
if ($ProjectRoot) {
    $projectRoot = (Resolve-Path -LiteralPath $ProjectRoot).Path
} else {
    $projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../../..')).Path
}

Write-Host "[1/5] Project root: $projectRoot" -ForegroundColor Gray

# Ensure log and config directories exist
$logDir = Join-Path $projectRoot 'src/backend/storage/logs'
$configDir = Join-Path $projectRoot 'src/backend/config'
New-Item -ItemType Directory -Path $logDir -Force | Out-Null
New-Item -ItemType Directory -Path $configDir -Force | Out-Null

# 2. Resolve PHP binary
if ($PhpPath) {
    $phpBinary = (Resolve-Path -LiteralPath $PhpPath).Path
} else {
    $candidatePhps = @(
        'C:\xampp\php\php.exe',
        (Join-Path $env:SystemDrive 'xampp\php\php.exe')
    )
    $foundPhp = $null
    foreach ($cand in $candidatePhps) {
        if (Test-Path -LiteralPath $cand) {
            $foundPhp = (Resolve-Path -LiteralPath $cand).Path
            break
        }
    }
    if (-not $foundPhp) {
        $phpCmd = Get-Command php.exe -ErrorAction SilentlyContinue
        if ($phpCmd) { $foundPhp = $phpCmd.Source }
    }
    if (-not $foundPhp) {
        throw "PHP executable not found. Please install XAMPP or specify -PhpPath."
    }
    $phpBinary = $foundPhp
}

Write-Host "[2/5] PHP Binary: $phpBinary" -ForegroundColor Green

# 3. Resolve Python binary (optional for ML features)
$pythonBinary = $null
if ($PythonPath) {
    $pythonBinary = (Resolve-Path -LiteralPath $PythonPath).Path
} else {
    $candidatePythons = @(
        (Join-Path $projectRoot 'venv/Scripts/python.exe'),
        (Join-Path $projectRoot '.venv/Scripts/python.exe'),
        'C:\xampp\python\python.exe',
        'C:\Python314\python.exe',
        'C:\Python312\python.exe',
        'C:\Python311\python.exe'
    )
    foreach ($cand in $candidatePythons) {
        if (Test-Path -LiteralPath $cand) {
            $pythonBinary = (Resolve-Path -LiteralPath $cand).Path
            break
        }
    }
    if (-not $pythonBinary) {
        $pyCmd = Get-Command python.exe -ErrorAction SilentlyContinue
        if ($pyCmd) { $pythonBinary = $pyCmd.Source }
    }
}
if ($pythonBinary) {
    Write-Host "[3/5] Python Binary: $pythonBinary" -ForegroundColor Green
} else {
    Write-Host "[3/5] Python Binary: (Not detected; core notifications remain functional)" -ForegroundColor Yellow
}

# Installation never changes the Administrator's email choices or verified transport gate.
Write-Host "[4/5] Preserving existing Store email settings." -ForegroundColor Gray

# 5. Register Windows Scheduled Tasks
Write-Host "[5/5] Registering Windows Scheduled Tasks..." -ForegroundColor Gray

$powershellBinary = Join-Path $env:SystemRoot 'System32/WindowsPowerShell/v1.0/powershell.exe'
$isSystemAccount = ($ServiceAccount -in @('NT AUTHORITY\SYSTEM', 'SYSTEM'))
if ($isSystemAccount) {
    $principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' -LogonType ServiceAccount -RunLevel Highest
} else {
    $principal = New-ScheduledTaskPrincipal -UserId $ServiceAccount -LogonType ServiceAccount -RunLevel Limited
}

# Task A: Install the forecasting runner with the resolved runtime paths.
$mlTaskName = 'RetailMind ML Scheduler'
$mlScript = Join-Path $projectRoot 'src/backend/scripts/install_forecasting_scheduler.ps1'
if (-not (Test-Path -LiteralPath $mlScript)) { throw "Missing forecasting installer: $mlScript" }
if (-not $pythonBinary) { throw 'Forecasting requires Python. Supply -PythonPath; forecasting installation cannot be skipped.' }
& $mlScript -ProjectRoot $projectRoot -PhpPath $phpBinary -PythonPath $pythonBinary -ServiceAccount $ServiceAccount -ModelStoragePath $ModelStoragePath -Force:$Force

# Task B: RetailMind Daily Notifications & Stock Brief (Daily at 3:00 AM Asia/Manila)
$dailyTaskName = 'RetailMind Daily Notifications'
if (Get-ScheduledTask -TaskName $dailyTaskName -ErrorAction SilentlyContinue) {
    Unregister-ScheduledTask -TaskName $dailyTaskName -Confirm:$false
}

$notifScript = Join-Path $projectRoot 'src/backend/scripts/run_notifications.php'
$notifLog = Join-Path $logDir 'daily-notifications.log'
$dailyCommand = "& '{0}' '{1}' *>> '{2}'" -f $phpBinary, $notifScript, $notifLog
$dailyAction = New-ScheduledTaskAction -Execute $powershellBinary -Argument (
    '-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -Command "{0}"' -f $dailyCommand
) -WorkingDirectory $projectRoot

# Daily trigger at 3:00 AM
$dailyTrigger = New-ScheduledTaskTrigger -Daily -At "03:00"
$dailySettings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew `
    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 30)

Register-ScheduledTask -TaskName $dailyTaskName -Action $dailyAction -Trigger $dailyTrigger `
    -Settings $dailySettings -Principal $principal `
    -Description 'RetailMind Daily Stock Brief, inventory alerts, and batch expiry reminders (daily at 3:00 AM; runs on startup if missed).' | Out-Null

Write-Host "      ✓ Registered task: $dailyTaskName (Daily at 03:00 AM, Catch-up enabled)" -ForegroundColor Green

# Task C: independent minute evaluator; never run daily maintenance at this frequency.
$shiftTaskName = 'RetailMind Shift Reminders'
$shiftInstaller = Join-Path $projectRoot 'src/backend/scripts/install_shift_reminder_scheduler.ps1'
& $shiftInstaller -ProjectRoot $projectRoot -PhpPath $phpBinary -ServiceAccount $ServiceAccount

# Optional Test Run
if ($TestRun) {
    Write-Host ""
    Write-Host "Executing immediate test run of Daily Notifications..." -ForegroundColor Cyan
    Push-Location -LiteralPath $projectRoot
    try {
        & $phpBinary $notifScript
    } finally {
        Pop-Location
    }
}

Write-Host ""
Write-Host "========================================================" -ForegroundColor Green
Write-Host "  SETUP COMPLETE! All scheduled tasks are active.       " -ForegroundColor Green
Write-Host "========================================================" -ForegroundColor Green
Write-Host "Tasks configured:"
Write-Host "  1. '$mlTaskName'           -> Runs every 5 minutes"
Write-Host "  2. '$dailyTaskName'  -> Runs daily at 3:00 AM (runs upon wake if missed)"
Write-Host "  3. '$shiftTaskName'  -> Evaluates every minute and at startup"
Write-Host "Logs are stored in: $logDir"
Write-Host ""
