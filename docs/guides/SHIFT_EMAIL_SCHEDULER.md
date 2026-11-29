# Shift email background task

Run in elevated PowerShell after configuring the installation and applying database migrations:

```powershell
.\src\backend\scripts\install_shift_reminder_scheduler.ps1 -ProjectRoot 'C:\xampp\htdocs\retailmind' -PhpPath 'C:\xampp\php\php.exe'
```

The combined `setup_scheduled_tasks.bat` also installs this task. Reinstallation
updates the same `RetailMind Shift Reminders` task and starts an immediate
evaluation. It does not reset delivery history or modify email settings. Daily
maintenance stays daily, backup checks stay hourly and forecasting stays every
five minutes.

The dedicated installer saves absolute runtime paths in ignored
`src/backend/config/shift_reminder_runner.json`. The task runs every minute and
at Windows startup under `NT AUTHORITY\SYSTEM`, without an interactive Windows
login, browser or Cashier session. `-ServiceAccount` may select another Windows
service account supported by Task Scheduler; it must already have access to the
project, PHP, `.env`, encrypted Brevo credentials, database and writable logs.
Use local installation paths and protect config/scripts from untrusted writes.
Administrator-owned settings still control all sends: central Email, master shift
reminders, explicit shift email and verified Brevo transport must all be enabled.

The Store PC, database and internet must be available. Powered-off or disconnected
installations cannot deliver email. At the first available evaluation on or after
the deadline, only reminders still within the inclusive 30-minute window may
send. Late catch-up does not send expired mail. A long-running task ignores
overlapping scheduler launches; durable database claims also protect manual or
restarted CLI runs. The five-minute execution limit bounds a stuck runner;
interrupted claims remain unknown and are never blindly resent.

```powershell
Get-ScheduledTask -TaskName 'RetailMind Shift Reminders'
Get-ScheduledTaskInfo -TaskName 'RetailMind Shift Reminders'
Start-ScheduledTask -TaskName 'RetailMind Shift Reminders'
Get-Content .\src\backend\storage\logs\shift-reminders.log -Tail 30
```

Check logs after a manual launch and after the next minute tick. `Ready` proves
only registration. Each execution logs its timestamp, CLI JSON and exit code.
The CLI's `accepted`, `failed`, `skipped`, `expired`, `unknown` counts are
cumulative durable recipient outcomes, not the number newly sent this run.
`accepted` means Brevo acceptance, never guaranteed inbox delivery. `failed`
records definite rejection/non-dispatch and retries after five minutes while
eligible. `skipped` indicates a recipient or policy gate; `expired` means the
allowed window passed. `unknown` means potentially dispatched without reliable
acceptance evidence, including an interrupted claim; inspect delivery evidence
and provider records before any manual intervention. A zero count can mean no
open eligible shifts. `shift_email_deliveries` and the shared
`email_delivery_log` retain per-recipient diagnostics. Exit code 1 or
`SHIFT_REMINDER_RUNNER_STARTUP` requires checking configured paths, PHP/database
availability, permissions and migrations. PHP exceptions are logged with context.

For a synthetic installed-task check (elevated Windows session, MySQL, PHP and
Node required):

```powershell
$env:RUN_DB_TESTS='1'
node src/backend/tests/shift_email_scheduler_test.js
```

This uses a random disposable database, unique SYSTEM task and temporary
installation. Only the existing fake clock/Brevo HTTP fixture is substituted;
the real installer, runner, CLI and evaluator run. No web server or authenticated
session starts. Cleanup removes only the synthetic task, database and temporary
installation. The test waits for a real minute trigger and exercises reinstall,
overlap, crash/unknown restart and short/expired outage recovery.
