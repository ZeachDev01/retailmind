[CmdletBinding(SupportsShouldProcess)]
param(
    [string]$ProjectRoot,
    [string]$PhpPath,
    [string]$ServiceAccount = 'NT AUTHORITY\SYSTEM',
    [string]$TaskName = 'RetailMind Shift Reminders',
    [switch]$Run
)
$ErrorActionPreference = 'Stop'
if (-not $ProjectRoot) { $ProjectRoot = Join-Path $PSScriptRoot '../../..' }
$ProjectRoot = (Resolve-Path -LiteralPath $ProjectRoot).Path
$configPath = Join-Path $ProjectRoot 'src/backend/config/shift_reminder_runner.json'
$logDir = Join-Path $ProjectRoot 'src/backend/storage/logs'
$log = Join-Path $logDir 'shift-reminders.log'
$script = Join-Path $ProjectRoot 'src/backend/scripts/run_shift_reminders.php'

if ($Run) {
    try {
        $config = Get-Content -LiteralPath $configPath -Raw | ConvertFrom-Json
        if ($config.project_root -ne $ProjectRoot) { throw 'Runner configuration belongs to another project. Reinstall the shift reminder task.' }
        Push-Location -LiteralPath $ProjectRoot
        try {
            Add-Content -LiteralPath $log -Encoding UTF8 -Value ((Get-Date -Format o) + ' evaluation_started')
            # Preserve PHP stderr and its exit code, including fatal startup failures.
            $ErrorActionPreference = 'Continue'
            & $config.php_binary $script *>&1 | Out-File -LiteralPath $log -Encoding UTF8 -Append
            $runnerExit = $LASTEXITCODE
        } finally { $ErrorActionPreference = 'Stop'; Pop-Location }
        Add-Content -LiteralPath $log -Encoding UTF8 -Value ((Get-Date -Format o) + ' exit_code=' + $runnerExit)
        exit $runnerExit
    } catch {
        $message = (Get-Date -Format o) + ' SHIFT_REMINDER_RUNNER_STARTUP: ' + $_.Exception.Message
        if (Test-Path -LiteralPath $logDir) { Add-Content -LiteralPath $log -Encoding UTF8 -Value $message }
        [Console]::Error.WriteLine($message)
        exit 1
    }
}

if (-not $PhpPath) { $PhpPath = (Get-Command php.exe -ErrorAction Stop).Source }
$PhpPath = (Resolve-Path -LiteralPath $PhpPath).Path
if (-not (Test-Path -LiteralPath $script -PathType Leaf)) { throw "Missing shift reminder CLI: $script" }
if ($PSCmdlet.ShouldProcess($TaskName, "Register and launch minute shift reminder task under $ServiceAccount")) {
    New-Item -ItemType Directory -Path $logDir, (Split-Path $configPath) -Force | Out-Null
    $config = @{ project_root = $ProjectRoot; php_binary = $PhpPath; service_account = $ServiceAccount }
    [IO.File]::WriteAllText($configPath, ($config | ConvertTo-Json), [Text.UTF8Encoding]::new($false))
    $runner = Join-Path $ProjectRoot 'src/backend/scripts/install_shift_reminder_scheduler.ps1'
    $powershell = Join-Path $env:SystemRoot 'System32/WindowsPowerShell/v1.0/powershell.exe'
    $action = New-ScheduledTaskAction -Execute $powershell -Argument ('-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File "{0}" -ProjectRoot "{1}" -Run' -f $runner, $ProjectRoot) -WorkingDirectory $ProjectRoot
    $principal = New-ScheduledTaskPrincipal -UserId $ServiceAccount -LogonType ServiceAccount -RunLevel Highest
    $startup = New-ScheduledTaskTrigger -AtStartup
    $repeat = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
    # Update one stable task; durable evaluator claims also protect manual/concurrent runs.
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger @($startup, $repeat) -Settings $settings -Principal $principal -Force | Out-Null
    Start-ScheduledTask -TaskName $TaskName
    Write-Output "Registered and launched shift reminders: $TaskName (every minute and startup)"
}
