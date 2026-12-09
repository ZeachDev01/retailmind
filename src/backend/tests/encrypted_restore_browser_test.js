const assert = require('node:assert/strict');
const { spawn, spawnSync } = require('node:child_process');
const { randomBytes } = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const { chromium } = require('playwright');

if (process.env.RUN_DB_TESTS !== '1') {
    console.log('Encrypted restore browser: skipped (set RUN_DB_TESTS=1; disposable database required)');
    process.exit(0);
}
async function runScenario(initiator) {
    const database = 'retailmind_theme_test_' + randomBytes(6).toString('hex');
    const php = process.env.PHP_BINARY || 'php';
    const testDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'rm-encrypted-restore-'));
    const env = { ...process.env, BACKUP_STORAGE_PATH: path.join(testDirectory, 'recovery') };
    const fixture = action => {
        const result = spawnSync(php, ['src/backend/tests/support/theme_fixture.php', action, database], { encoding: 'utf8', env });
        assert.equal(result.status, 0, result.stderr || result.stdout);
        return result.stdout;
    };
    let browser, server;
    try {
        const data = JSON.parse(fixture('create'));
        fixture('reports');
        fixture('receipts');
        const listener = net.createServer();
        await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
        const origin = 'http://127.0.0.1:' + listener.address().port;
        await new Promise(resolve => listener.close(resolve));
        // Reproduce hosts ignoring per-directory PHP memory settings.
        const log = fs.openSync(path.join(testDirectory, 'server.log'), 'w');
        server = spawn(php, ['-d', 'memory_limit=128M', '-S', origin.slice(7), '-t', 'src/frontend', 'src/backend/tests/support/theme_router.php'],
            { env: { ...env, RM_THEME_TEST_DATABASE: database }, stdio: ['ignore', log, log] });
        fs.closeSync(log);
        for (let attempt = 0; attempt < 100; attempt++) {
            try { if ((await fetch(origin)).ok) break; } catch {}
            await new Promise(resolve => setTimeout(resolve, 50));
        }
        browser = await chromium.launch({ headless: true });
        const login = async role => {
            const context = await browser.newContext();
            const page = await context.newPage();
            await page.goto(origin + '/?login=1');
            await page.locator('#landing-login-username').fill('theme_' + role);
            await page.locator('#landing-login-password').fill(data.password);
            await Promise.all([page.waitForURL(/\/components\//), page.getByRole('button', { name: 'Log in', exact: true }).click()]);
            return { context, page };
        };
        const admin = await login(initiator);
        const superAdmin = await login('super_admin');
        const manager = await login('inventory_manager');
        const adminUrl = origin + '/components/administrator/database_backup.php';
        const restoreUrl = origin + '/components/backup/restore.php';
        assert.equal((await manager.context.request.post(restoreUrl)).status(), 403);
        assert.equal((await admin.context.request.post(restoreUrl)).status(), 403, 'Restore rejects missing CSRF');
        await admin.page.goto(adminUrl);
        await Promise.all([admin.page.waitForNavigation(), admin.page.locator('[data-backup-create]').click()]);
        const href = await admin.page.locator('[data-backup-download]').getAttribute('href');
        assert(href, await admin.page.locator('body').innerText());
        const download = await admin.context.request.get(new URL(href, origin).href);
        assert.equal(download.status(), 200);
        const bytes = await download.body();
        assert.equal(bytes.subarray(0, 8).toString(), 'RMSTORE2');
        assert(!bytes.includes(Buffer.from('CREATE TABLE')), 'Downloaded backup cannot be read or imported as SQL');
        data.password = JSON.parse(fixture('backup_password_change')).password;
        Object.assign(admin, await login(initiator));
        Object.assign(superAdmin, await login('super_admin'));
        Object.assign(manager, await login('inventory_manager'));
        const keyUrl = origin + '/components/backup/recovery_key.php';
        await superAdmin.page.goto(origin + '/components/system_administrator/backup_restore.php');
        const keyCsrf = await superAdmin.page.locator('input[name="csrf_token"]').first().inputValue();
        assert.equal((await superAdmin.context.request.get(keyUrl)).status(), 405, 'Key access requires POST');
        assert.equal((await superAdmin.context.request.post(keyUrl)).status(), 403, 'Key export requires CSRF');
        const deniedKey = await superAdmin.context.request.post(keyUrl, { maxRedirects: 0, form: {
            csrf_token: keyCsrf, key_action: 'download', key_password: 'wrong-password'
        } });
        assert.equal(deniedKey.status(), 303, 'Wrong password cannot export a key');
        await admin.page.goto(adminUrl);
        const adminKeyCsrf = await admin.page.locator('input[name="csrf_token"]').first().inputValue();
        assert.equal((await manager.context.request.post(keyUrl)).status(), 403, 'Staff cannot manage recovery keys');
        const keyDownload = await admin.context.request.post(keyUrl, { form: {
            csrf_token: adminKeyCsrf, key_action: 'download', key_password: data.password
        } });
        assert.equal(keyDownload.status(), 200);
        assert.match(keyDownload.headers()['cache-control'], /(?:^|,\s*)no-store(?:,|$)/);
        const recoveryKey = await keyDownload.body();
        assert.match(recoveryKey.toString(), /^[a-f0-9]{64}\n$/);
        assert(!bytes.includes(recoveryKey.subarray(0, 64)), 'Backup does not contain its decryption key');
        const keyImport = await admin.context.request.post(keyUrl, { maxRedirects: 0, multipart: {
            csrf_token: adminKeyCsrf, key_action: 'import', key_password: data.password,
            recovery_key: { name: 'recovery.key', mimeType: 'application/octet-stream', buffer: recoveryKey }
        } });
        assert.equal(keyImport.status(), 303, 'Recovery key can be imported without replacing the destination key');
        const start = async password => {
            await admin.page.goto(adminUrl);
            const csrf = await admin.page.locator('input[name="csrf_token"]').first().inputValue();
            return admin.context.request.post(restoreUrl, { maxRedirects: 0, multipart: {
                csrf_token: csrf, confirm_replacement: '1', restore_password: password,
                backup_file: { name: 'store.rmpkg', mimeType: 'application/octet-stream', buffer: bytes }
            } });
        };
        await start(data.password);
        assert(!fs.existsSync(path.join(env.BACKUP_STORAGE_PATH, 'restore-state.json')), 'Missing approval leaves destination untouched');
        const identityUrl = origin + '/components/system_administrator/identity_reconciliation.php';
        await admin.page.goto(identityUrl);
        assert.match(await admin.page.locator('.reconcile-steps [aria-current="step"]').innerText(), /Select package/);
        await start('Wrong destination password');
        assert(!fs.existsSync(path.join(env.BACKUP_STORAGE_PATH, 'restore-state.json')), 'Wrong password leaves Store open');
        const backupPage = initiator === 'super_admin' ? origin + '/components/system_administrator/backup_restore.php' : adminUrl;
        await admin.page.goto(backupPage);
        await admin.page.locator('#incoming-package').setInputFiles({ name: 'store.rmpkg', mimeType: 'application/octet-stream', buffer: bytes });
        await admin.page.getByRole('button', { name: 'Review backup', exact: true }).click();
        const reviewDialog = admin.page.getByRole('dialog');
        await reviewDialog.getByLabel('Current login password').fill('Wrong destination password');
        await reviewDialog.getByRole('button', { name: 'Review backup', exact: true }).click();
        await reviewDialog.getByRole('alert').waitFor({ timeout: 5000 });
        assert.equal(admin.page.url(), backupPage, 'An invalid password keeps the operator at backup authorization');
        assert.equal(await admin.page.locator('#incoming-package').evaluate(input => input.files.length), 1);
        assert.equal(await reviewDialog.getByLabel('Current login password').inputValue(), '');
        await admin.page.locator('#incoming-password').fill(data.password);
        await Promise.all([admin.page.waitForResponse(r => r.url() === identityUrl && r.request().method() === 'POST'), admin.page.getByRole('dialog').getByRole('button', { name: 'Review backup', exact: true }).click()]);
        await admin.page.locator('#resolution-1').waitFor();
        assert.match(await admin.page.locator('.reconcile-steps [aria-current="step"]').innerText(), /Review identities/);
        assert.equal(await admin.page.locator('#identity-package').isVisible(), false, 'Reviewed package is summarized instead of prompting again');
        assert.equal(await admin.page.locator('#identity-password').isVisible(), false, 'Verified password is retained without another prompt');
        assert.equal(await admin.page.getByText('Your current destination login password is incorrect.', {exact: true}).count(), 0);
        assert.equal(await admin.page.locator('[data-selected-package-name]').innerText(), 'store.rmpkg');
        assert.equal(await admin.page.locator('fieldset legend').first().evaluate(el => el.getBoundingClientRect().width), 1, 'Identity legends remain available to screen readers without duplicating visible names');
        for (const resolution of await admin.page.locator('[data-account-action]').all()) {
            const id = (await resolution.getAttribute('id')).replace('resolution-', '');
            await resolution.selectOption('link');
            await admin.page.locator('#destination-' + id).selectOption(String(id));
        }
        assert.deepEqual(await admin.page.locator('[data-identity-form]').evaluate(form => Array.from(form.elements)
            .filter(input => input.willValidate && !input.validity.valid).map(input => input.name)), [], 'Account review retains required inputs');
        await Promise.all([admin.page.waitForResponse(r => r.url() === identityUrl && r.request().method() === 'POST'), admin.page.getByRole('button', { name: 'Review resolutions', exact: true }).click()]);
        await admin.page.locator('[data-start-restore]').waitFor();
        assert.match(await admin.page.locator('.reconcile-steps [aria-current="step"]').innerText(), /Confirm restoration/);
        assert.equal(await admin.page.locator('.reconcile-reference').isVisible(), false, 'Completed identity review hides destination people and resolved conflicts');
        assert.equal(await admin.page.locator('.resolution-list').isVisible(), false, 'Completed identity review hides account decision controls');
        assert.equal(await admin.page.locator('#identity-password').inputValue(), data.password, 'Password entered once survives review');
        assert.equal(await admin.page.locator('#identity-package').evaluate(input => input.files.length), 1, 'Package stays selected');
        assert(!fs.existsSync(path.join(env.BACKUP_STORAGE_PATH, 'reconciliation-approval.json')), 'No separate approval needed before final confirmation');
        await Promise.all([admin.page.waitForResponse(r => r.url() === identityUrl && r.request().method() === 'POST'), admin.page.getByRole('button', {name: 'Edit account choices'}).click()]);
        await admin.page.locator('.resolution-list').waitFor({state: 'visible'});
        assert.match(await admin.page.locator('.reconcile-steps [aria-current="step"]').innerText(), /Review identities/);
        assert.equal(await admin.page.locator('#resolution-1').inputValue(), 'link', 'Editing retains the account decision');
        assert.equal(await admin.page.locator('#destination-1').inputValue(), '1', 'Editing retains the chosen destination');
        await Promise.all([admin.page.waitForResponse(r => r.url() === identityUrl && r.request().method() === 'POST'), admin.page.getByRole('button', {name: 'Review resolutions', exact: true}).click()]);
        await admin.page.locator('[data-start-restore]').waitFor();
        await admin.page.reload();
        assert.match(await admin.page.locator('.reconcile-steps [aria-current="step"]').innerText(), /Confirm restoration/, 'Refresh preserves completed review');
        assert.equal(await admin.page.locator('#identity-password').inputValue(), '', 'Refresh never restores a stored password');
        assert.equal(await admin.page.locator('#identity-password').isVisible(), false, 'Refresh keeps the password in the action dialog');
        for (const width of [390, 1440]) {
            await admin.page.setViewportSize({ width, height: 960 });
            assert(await admin.page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1), 'Restore form fits viewport');
        }
        const csrf = await admin.page.locator('input[name="csrf_token"]').first().inputValue();
        const choices = await admin.page.locator('[data-identity-form]').evaluate(form => Object.fromEntries(
            Array.from(new FormData(form)).filter(([name]) => name.startsWith('people['))
        ));
        const invalidRestore = async fields => admin.context.request.post(restoreUrl, { maxRedirects: 0, multipart: {
            csrf_token: csrf, confirm_replacement: '1', restore_password: data.password,
            package_hash: await admin.page.locator('input[name="package_hash"]').inputValue(), ...choices,
            backup_file: { name: 'store.rmpkg', mimeType: 'application/octet-stream', buffer: bytes }, ...fields
        } });
        await invalidRestore({ package_hash: 'changed-package' });
        assert(!fs.existsSync(path.join(env.BACKUP_STORAGE_PATH, 'restore-state.json')), 'Changed package cannot start replacement');
        await invalidRestore({ confirm_replacement: '' });
        assert(!fs.existsSync(path.join(env.BACKUP_STORAGE_PATH, 'restore-state.json')), 'Final confirmation is mandatory');
        await invalidRestore({ restore_password: 'Wrong destination password' });
        assert(!fs.existsSync(path.join(env.BACKUP_STORAGE_PATH, 'restore-state.json')), 'Wrong password cannot authorize account choices');
        await admin.page.locator('input[name="confirm_replacement"]').check();
        await admin.page.locator('[data-start-restore]').click();
        const restoreDialog = admin.page.getByRole('dialog', {name: 'Restore and verify'});
        await restoreDialog.getByLabel('Current login password').fill(data.password);
        await Promise.all([admin.page.waitForURL(/\/backup\/recovery\.php/, { timeout: 120000 }), restoreDialog.getByRole('button', {name: 'Restore and verify'}).click()]);
        const preparation = JSON.parse(fs.readFileSync(path.join(env.BACKUP_STORAGE_PATH, 'reconciliation-approval.json')));
        assert.equal(preparation.approved_by_role, initiator, 'Restoring administrator records their own account choices');
        const state = JSON.parse(fs.readFileSync(path.join(env.BACKUP_STORAGE_PATH, 'restore-state.json')));
        assert.equal(state.stage, 'operator_review_pending', await admin.page.locator('body').innerText());
        assert.equal((await admin.context.request.get(origin + '/')).status(), 503, 'Store remains paused for verification');
        assert(fs.existsSync(path.join(env.BACKUP_STORAGE_PATH, 'safety-' + state.safety_operation_id, 'safety.rmpkg')));
        await admin.page.locator('#recovery-username').fill('theme_' + initiator);
        await admin.page.locator('#recovery-password').fill(data.password);
        await Promise.all([admin.page.waitForNavigation(), admin.page.locator('[data-recovery-submit="login"]').click()]);
        for (const key of ['stock', 'receipt', 'upload', 'attribution']) await admin.page.locator(`[data-recovery-confirm="${key}"]`).check();
        await Promise.all([admin.page.waitForNavigation(), admin.page.locator('[data-recovery-submit="checklist"]').click()]);
        admin.page.on('dialog', dialog => dialog.accept());
        await admin.page.locator('#reopen-operator-password').fill(data.password);
        await admin.page.locator('#confirm-one-active').check();
        await Promise.all([admin.page.waitForNavigation(), admin.page.locator('[data-recovery-submit="reopen"]').click()]);
        assert.equal(await admin.page.locator('[data-recovery-status="online"]').count(), 1, await admin.page.locator('body').innerText());
        assert.notEqual((await fetch(origin)).status, 503);
        assert.equal((await superAdmin.context.request.get(identityUrl, { maxRedirects: 0 })).status(), 302, 'Restore invalidates prior sessions');
        const signedInAgain = await login('admin');
        assert.equal((await signedInAgain.page.goto(adminUrl)).status(), 200, 'Preserved destination credentials work after reopening');
        console.log('Encrypted restore browser: passed for ' + initiator + ' (128 MB runtime, capture, private download, self-authorized restore, role/CSRF/password rejection, initial replacement, safety checkpoint, review, reopen, fresh login)');
    } finally {
        if (browser) await browser.close();
        if (server) server.kill();
        const statePath = path.join(env.BACKUP_STORAGE_PATH, 'restore-state.json');
        if (fs.existsSync(statePath)) fs.unlinkSync(statePath);
        fixture('cleanup');
        const relative = path.relative(os.tmpdir(), testDirectory);
        assert(relative.startsWith('rm-encrypted-restore-') && !relative.includes(path.sep));
        fs.rmSync(testDirectory, { recursive: true, force: true });
    }
}
(async () => {
    for (const role of ['admin', 'super_admin']) await runScenario(role);
})().catch(error => { console.error(error); process.exitCode = 1; });
