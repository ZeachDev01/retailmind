const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
if (process.env.RUN_DB_TESTS !== '1') throw new Error('RUN_DB_TESTS=1 required');
const ownsDatabase = !process.env.RM_SHIFT_EMAIL_DATABASE;
const database = process.env.RM_SHIFT_EMAIL_DATABASE || 'retailmind_theme_test_' + require('node:crypto').randomBytes(6).toString('hex');
assert.match(database || '', /^retailmind_theme_test_[a-f0-9]{12}$/);
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'rm513-'));
const capture = path.join(directory, 'messages');
const scenario = path.join(directory, 'scenario.json');
fs.writeFileSync(scenario, JSON.stringify({capture}));

function php(args) {
    const result = spawnSync('php', args, {encoding: 'utf8'});
    assert.equal(result.status, 0, result.stderr || result.stdout);
    return result.stdout;
}
function mutate(sql) {
    const file = path.join(directory, 'mutation.sql'); fs.writeFileSync(file, sql);
    php(['src/backend/tests/support/shift_reminder_fixture.php', 'email-mutate', database, file]);
}
function setup(sql = '') {
    php(['src/backend/tests/support/shift_reminder_fixture.php', 'email-setup', database]);
    fs.writeFileSync(capture, '');
    fs.writeFileSync(scenario, JSON.stringify({capture}));
    if (sql) mutate(sql);
}
function evaluate(time = '2026-11-30 20:30:00', options = {}) {
    fs.writeFileSync(scenario, JSON.stringify({capture, ...options}));
    return JSON.parse(php(['src/backend/tests/support/shift_email_evaluator.php', database, time, scenario]));
}
const messages = () => fs.readFileSync(capture, 'utf8').trim().split('\n').filter(Boolean).map(line => JSON.parse(line));
const setting = (key, value) => `UPDATE store_settings SET setting_value='${value}' WHERE setting_key='${key}'`;
async function main() {
    if (ownsDatabase) php(['src/backend/tests/support/theme_fixture.php','create',database]);
    setup();
    assert.equal(evaluate('2026-11-30 20:29:59').accepted, 0);
    assert.equal(evaluate().accepted, 2);
    assert.equal(messages().length, 2);
    for (const payload of messages()) {
        assert.equal(payload.to.length, 1);
        assert.match(payload.textContent, /Fixture Store[\s\S]*Theme Test cashier[\s\S]*Theme Register[\s\S]*Nov 30, 2026 8:00 AM Philippine time[\s\S]*still open/);
        assert.match(payload.htmlContent, /Retail/);
        assert.doesNotMatch(payload.textContent, /opening_cash|password|account2@|account3@/);
        assert.match(payload.textContent, payload.to[0].email === 'account4@example.test' ? /cashier\/shifts.php\?tab=close/ : /administrator\/shift_report.php\?shift_id=1/);
    }
    evaluate(); evaluate('2026-11-30 20:40:00');
    assert.equal(messages().length, 2, 'Restarts never resend accepted mail');
    setup(); assert.equal(evaluate('2026-11-30 21:00:00').accepted, 2);
    setup(); assert.equal(evaluate('2026-11-30 21:00:01').expired, 2); assert.equal(messages().length, 0);
    for (const [opened, before, due] of [
        ['2026-11-30 21:00:00','2026-11-30 21:29:59','2026-11-30 21:30:00'],
        ['2026-11-30 20:00:00','2026-11-30 20:29:59','2026-11-30 20:30:00'],
        ['2026-11-30 23:45:00','2026-12-01 00:14:59','2026-12-01 00:15:00']]) {
        setup(`UPDATE cashier_shifts SET opened_at='${opened}',locked_at='${opened}' WHERE shift_id=1`);
        assert.equal(evaluate(before).accepted, 0); assert.equal(evaluate(due).accepted, 2);
    }
    for (const key of ['shift_reminder_enabled','shift_reminder_email_enabled','notify_email','store_email_alerts_enabled']) {
        setup(setting(key, '0')); assert.equal(evaluate().accepted, 0, key); assert.equal(messages().length, 0);
        mutate(setting(key, '1')); assert.equal(evaluate().accepted, 2);
    }
    setup(); assert.equal(evaluate(undefined, {mailer:'disabled'}).accepted, 0); assert.equal(messages().length, 0);
    setup("UPDATE users SET email=NULL WHERE user_id=4");
    assert.deepEqual(evaluate(), {accepted:1,failed:0,skipped:1,expired:0,unknown:0});
    setup("UPDATE users SET email='invalid-address' WHERE user_id=4"); assert.equal(evaluate().skipped, 1);
    setup("UPDATE users SET status='inactive' WHERE user_id=4"); assert.equal(evaluate().accepted, 1);
    setup("UPDATE user_roles SET role_id=3 WHERE user_id=4"); assert.equal(evaluate().accepted, 1); mutate('UPDATE user_roles SET role_id=4 WHERE user_id=4');
    setup("UPDATE users SET email=' ACCOUNT1@example.test ' WHERE user_id=4");
    assert.equal(evaluate().accepted, 1); assert.equal(messages().length, 1);
    setup("INSERT INTO users(user_id,first_name,display_name,username,password_hash,role_id,email) VALUES (5,'Second','Second Administrator','second_admin','unused',1,'second@example.test'); INSERT INTO user_roles(user_id,role_id,is_primary) VALUES(5,1,1)");
    assert.equal(evaluate().accepted, 3); assert.equal(messages().length, 3);
    mutate('DELETE FROM shift_email_deliveries; DELETE FROM user_roles WHERE user_id=5');
    assert.equal(evaluate().accepted,3,'Unmapped legacy Administrator uses primary role');
    mutate('DELETE FROM shift_email_deliveries; INSERT INTO user_roles(user_id,role_id,is_primary) VALUES(5,3,1)');
    assert.equal(evaluate().accepted,2,'Assignments override historical primary role');
    mutate('DELETE FROM user_roles WHERE user_id=5; DELETE FROM users WHERE user_id=5');
    setup();
    const rejection = {responses:{'account4@example.test':{status:400,body:'{"message":"definite rejection"}'}}};
    assert.deepEqual(evaluate(undefined,rejection), {accepted:1,failed:1,skipped:0,expired:0,unknown:0});
    evaluate('2026-11-30 20:34:59'); assert.equal(messages().length, 2);
    assert.equal(evaluate('2026-11-30 20:35:00').accepted, 2); assert.equal(messages().length, 3);
    setup(); evaluate(undefined, rejection);
    mutate(setting('shift_reminder_email_enabled','0')); evaluate('2026-11-30 20:35:00'); assert.equal(messages().length, 2);
    mutate(setting('shift_reminder_email_enabled','1')); evaluate('2026-11-30 20:35:00'); assert.equal(messages().length, 3);
    setup(); evaluate(undefined, {responses:{'account4@example.test':{status:0,error:'Connection refused',not_sent:true}}});
    assert.equal(evaluate('2026-11-30 20:35:00').accepted,2); assert.equal(messages().length,3);
    setup(); evaluate(undefined, {responses:{'account4@example.test':{status:0,error:'Timeout after dispatch'}}});
    assert.equal(evaluate('2026-11-30 20:35:00').unknown, 1); assert.equal(messages().length, 2);
    setup(); evaluate(undefined, rejection); assert.equal(evaluate('2026-11-30 21:00:01').expired, 1); assert.equal(messages().length,2);
    setup(); evaluate(undefined, rejection); mutate("UPDATE cashier_shifts SET status='closed' WHERE shift_id=1");
    evaluate('2026-11-30 20:35:00'); assert.equal(messages().length, 2);
    setup(); evaluate(undefined, {after_send_sql:"UPDATE cashier_shifts SET status='closed' WHERE shift_id=1"});
    assert.equal(messages().length, 1, 'Closing during another recipient dispatch suppresses the pending recipient');
    setup(); evaluate(undefined, {after_send_sql:setting('shift_reminder_email_enabled','0')});
    assert.equal(messages().length, 1);
    setup(); assert.equal(evaluate('2026-11-30 20:45:00').accepted, 2, 'Short outage catches up');
    setup(); assert.equal(evaluate('2026-12-01 20:30:00').accepted, 0, 'Old shifts never receive a new daily occurrence');
    setup(); evaluate(undefined, rejection); mutate(setting('shift_reminder_time','20:20'));
    evaluate('2026-11-30 20:55:00'); assert.equal(messages().length, 3);
    setup(); evaluate(undefined, rejection); mutate(setting('shift_reminder_time','20:30'));
    evaluate('2026-11-30 21:00:01'); assert.equal(messages().length, 2, 'Changed schedule cannot extend first dispatch window');
    setup(); evaluate(undefined, rejection); mutate(setting('shift_reminder_time','20:30'));
    assert.equal(evaluate('2026-11-30 21:00:00', {clock_times: ['2026-11-30 21:00:00','2026-11-30 21:00:00','2026-11-30 21:00:01']}).expired, 1);
    assert.equal(messages().length, 2, 'Retry cannot cross original expiry between claim and dispatch after a schedule change');
    evaluate('2026-11-30 21:00:02'); assert.equal(messages().length, 2, 'Expired retry retains its original cutoff on later runs');
    setup(); evaluate(undefined, rejection); mutate(setting('shift_reminder_time','20:30'));
    assert.equal(evaluate('2026-11-30 21:00:00').accepted, 2, 'Retry remains eligible at the inclusive original cutoff');
    setup();
    fs.writeFileSync(scenario, JSON.stringify({capture,crash_after_capture:true}));
    const crashed = spawnSync('php',['src/backend/tests/support/shift_email_evaluator.php',database,'2026-11-30 20:30:00',scenario]);
    assert.equal(crashed.status,7);
    assert.equal(evaluate('2026-11-30 20:35:00').unknown,1); assert.equal(messages().length,2,'Crash never blindly retries potentially accepted mail');
    setup();
    fs.writeFileSync(scenario, JSON.stringify({capture,delay_ms:250}));
    const {spawn} = require('node:child_process');
    const worker = () => new Promise((resolve,reject) => {
        const child = spawn('php',['src/backend/tests/support/shift_email_evaluator.php',database,'2026-11-30 20:30:00',scenario]);
        let error=''; child.stderr.on('data',chunk=>error+=chunk);
        child.on('exit',code=>code===0?resolve():reject(new Error(error)));
    });
    await Promise.all([worker(),worker(),worker()]);
    assert.equal(messages().length, 2, 'Concurrent evaluators atomically claim once');
    console.log('Shift email CLI acceptance passed: timing, gates, recipients, privacy, retries, restarts and concurrency.');
}
main().catch(error => { console.error(error); process.exitCode=1; }).finally(() => {
    if (ownsDatabase) php(['src/backend/tests/support/theme_fixture.php','cleanup',database]);
    fs.rmSync(directory,{recursive:true,force:true});
});
