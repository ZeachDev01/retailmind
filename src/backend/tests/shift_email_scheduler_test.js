const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
if (process.env.RUN_DB_TESTS !== '1') throw new Error('RUN_DB_TESTS=1 required; elevated Windows PowerShell and MySQL required');
const root = path.resolve(__dirname, '../../..');
const database = 'retailmind_theme_test_' + require('node:crypto').randomBytes(6).toString('hex');
const installation = fs.mkdtempSync(path.join(os.tmpdir(), 'RetailMind scheduler 514 '));
const task = 'RetailMind Synthetic 514 ' + database.slice(-12);
const scripts = path.join(installation, 'src/backend/scripts');
const capture = path.join(installation, 'messages');
const logPath = path.join(installation, 'src/backend/storage/logs/shift-reminders.log');
const scenario = path.join(installation, 'scenario.json');
const time = path.join(installation, 'time');
const installer = path.join(root, 'src/backend/scripts/install_shift_reminder_scheduler.ps1');
function command(binary, args) {
    const result = spawnSync(binary, args, {encoding:'utf8', cwd:root});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout.trim();
}
const php = args => command('php', args);
const ps = code => command('powershell.exe', ['-NoProfile','-NonInteractive','-Command',code]);
const quote = value => "'" + value.replaceAll("'", "''") + "'";
const install = () => command('powershell.exe',['-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',installer,'-ProjectRoot',installation,'-PhpPath',command('where.exe',['php']).split(/\r?\n/)[0],'-TaskName',task]);
const count = () => fs.readFileSync(capture,'utf8').trim().split('\n').filter(Boolean).length;
const pause = ms => new Promise(resolve=>setTimeout(resolve,ms));
async function waitFor(predicate, label, timeout = 85000) {
    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) { if (predicate()) return; await pause(1000); }
    throw new Error('Timed out: ' + label);
}
function setup(at, options = {}) {
    php(['src/backend/tests/support/shift_reminder_fixture.php','email-setup',database]);
    fs.writeFileSync(capture,''); fs.writeFileSync(time,at);
    fs.writeFileSync(scenario,JSON.stringify({capture,...options}));
}
const start = () => ps(`Start-ScheduledTask -TaskName ${quote(task)}`);
const idle = () => ps(`(Get-ScheduledTask -TaskName ${quote(task)}).State`) !== 'Running';
const completed = () => fs.existsSync(logPath) ? (fs.readFileSync(logPath,'utf8').match(/exit_code=/g)||[]).length : 0;
async function completedRun(launch, label) {
    const before=completed(); launch();
    await waitFor(()=>completed()>before && idle(),label);
}
async function main() {
    assert.ok(fs.existsSync(installer), 'Dedicated public scheduler installer exists');
    php(['src/backend/tests/support/theme_fixture.php','create',database]);
    fs.mkdirSync(scripts,{recursive:true});
    fs.copyFileSync(installer,path.join(scripts,path.basename(installer)));
    // Only the existing controlled clock/HTTP fixture replaces the production CLI in this temp installation.
    fs.writeFileSync(path.join(scripts,'run_shift_reminders.php'), `<?php\n$argv=[__FILE__,${JSON.stringify(database)},trim(file_get_contents(${JSON.stringify(time.replaceAll('\\','/'))})),${JSON.stringify(scenario.replaceAll('\\','/'))}];\nrequire ${JSON.stringify(path.join(root,'src/backend/tests/support/shift_email_evaluator.php').replaceAll('\\','/'))};\n`);
    setup('2026-11-30 20:29:59'); await completedRun(install,'initial installed run');
    assert.equal(count(),0);
    const config = JSON.parse(ps(`$t=Get-ScheduledTask -TaskName ${quote(task)}; @{interval=$t.Triggers[1].Repetition.Interval; startup=$t.Triggers[0].CimClass.CimClassName; identity=$t.Principal.UserId; overlap=[string]$t.Settings.MultipleInstances} | ConvertTo-Json`));
    assert.equal(config.interval,'PT1M'); assert.equal(config.startup,'MSFT_TaskBootTrigger'); assert.equal(config.overlap,'IgnoreNew'); assert.match(config.identity,/SYSTEM|S-1-5-18/);
    // No web server, browser, login or session is created by this suite. Let the real minute trigger fire.
    fs.writeFileSync(time,'2026-11-30 20:30:00');
    await waitFor(()=>count()===2 && idle(),'first real minute tick');
    await completedRun(install,'reinstallation'); assert.equal(count(),2);
    assert.equal(ps(`@(Get-ScheduledTask -TaskName ${quote(task)}).Count`),'1');
    setup('2026-11-30 20:30:00',{delay_ms:2500}); start(); await waitFor(()=>count()>0,'overlap capture'); start();
    php(['src/backend/tests/support/shift_email_evaluator.php',database,'2026-11-30 20:30:00',scenario]);
    await waitFor(idle,'overlap complete'); assert.equal(count(),2);
    setup('2026-11-30 20:30:00',{crash_after_capture:true}); start(); await waitFor(()=>count()===1 && idle(),'crashed worker');
    fs.writeFileSync(scenario,JSON.stringify({capture})); start(); await waitFor(()=>count()===2 && idle(),'restarted worker');
    await completedRun(start,'unknown terminal'); assert.equal(count(),2);
    ps(`Disable-ScheduledTask -TaskName ${quote(task)} | Out-Null`); setup('2026-11-30 20:45:00');
    await completedRun(install,'short outage catch-up'); assert.equal(count(),2);
    ps(`Disable-ScheduledTask -TaskName ${quote(task)} | Out-Null`); setup('2026-11-30 21:00:01');
    await completedRun(install,'expired outage catch-up'); assert.equal(count(),0);
    const log=fs.readFileSync(logPath,'utf8');
    assert.match(log,/"unknown":1/); assert.match(log,/"expired":2/); assert.match(log,/exit_code=7/);
    console.log('Installed SYSTEM scheduler passed: real minute tick, no browser/session, reinstall, overlap, crash/unknown restart, short/expired outage.');
    console.log(log.trim().split(/\r?\n/).slice(-10).join('\n'));
}
main().catch(error=>{console.error(error);process.exitCode=1;}).finally(()=>{
    try {
        ps(`$t=Get-ScheduledTask -TaskName ${quote(task)} -ErrorAction SilentlyContinue; if($t){Stop-ScheduledTask -TaskName ${quote(task)}; Unregister-ScheduledTask -TaskName ${quote(task)} -Confirm:$false}; exit 0`);
    } finally {
        try { php(['src/backend/tests/support/theme_fixture.php','cleanup',database]); }
        finally { fs.rmSync(installation,{recursive:true,force:true}); }
    }
});
