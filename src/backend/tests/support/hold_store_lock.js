const {spawn} = require('node:child_process');
const {once} = require('node:events');
const path = require('node:path');

// Keep a separate database connection alive until the browser observes the refusal.
module.exports = async function holdStoreLock(database, kind = 'gate', env = process.env) {
    const holder = spawn(env.PHP_BINARY || 'php', [path.join(__dirname, 'theme_fixture.php'),
        'concurrent_hold', database, kind], {env, stdio: ['pipe', 'pipe', 'inherit']});
    const closed = once(holder, 'close');
    const ready = await Promise.race([once(holder.stdout, 'data'), closed]);
    if (String(ready[0]).trim() !== 'ready') {
        holder.stdin.end();
        throw new Error('Could not hold Store lock: ' + kind);
    }
    return async () => {
        holder.stdin.end('release\n');
        const [code] = await closed;
        if (code !== 0) throw new Error('Store lock holder failed: ' + kind);
    };
};
