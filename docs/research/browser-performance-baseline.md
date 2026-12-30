# Browser baseline for #519

Windows loopback on 2026-12-20, PHP 8.5.1 development server, MariaDB 10.11.16, Node 26.1.0 and headless Chromium 156.0.8078.4. Application revision `9a8f55c1`, browser harness and fixture in `73164643`. The original test timed out after 30 seconds on the hidden Stock Overview search field.

## What this measures

- Each round runs desktop at 1440 × 900 unthrottled, then mobile at 390 × 844 with Chromium page-level throttling of 150 ms latency, 200,000 B/s download, 93,750 B/s upload and 4× CPU slowdown. Background service worker requests can bypass page throttling. A worker response can be a fresh navigation, so its presence alone does not establish a cache hit.
- Each device gets a recreated disposable theme database with one active Product, one batch, ten loose pieces, an open Cashier Shift, one Held Sale and one recorded sale. Each screen gets a fresh browser context. Authenticated screens start with a separate HTTP login before page timing. The immediate repeat stays in that context.
- Login accepts a test username and the password visibility toggle works. No login is submitted on that screen. Cashier POS shows Products directly, so the test selects All. The Inventory Manager opens Products on Stock Overview. Both searches must show no matches and then return **Theme Test Item** for `Theme`. Session HTML must be marked `no-store`.
- Request time spans the document's `requestStart` through `responseEnd`. Usable time starts at navigation and ends after DOM readiness, the applicable click and successful input readback. It includes automation overhead. Search results are verified afterward. Counts include the navigation and completed HTTP(S) Resource Timing entries, including cached entries, sampled 300 ms after load and checks. Transfers sum browser-reported `transferSize`, including estimated headers. They exclude setup logins and can omit background traffic.
- The per-visit `encoding` histogram counts observed HTTP response headers outside disk cache and service worker responses. `none` means no Content-Encoding header. An empty histogram supplies no compression evidence.

## Loopback results

The table shows medians from the [original three rounds](../verification/evidence/page-load-519-initial.json). The [full comparison](../verification/concurrent-use-516.md) uses a separate [20-round baseline](../verification/evidence/page-load-519.json) measured on 2026-12-21. With fewer than 20 successful visits per group, p95 is withheld. A failed first visit has no repeat. No payments or changes to stock were attempted.

| Environment | Profile | Page | Visit | Passed | Failed | Request ms | Usable ms | Transfer B | Requests |
|---|---|---|---|---:|---:|---:|---:|---:|---:|
| php-loopback | desktop | login | first | 3 | 0 | 6 | 212 | 657087 | 13 |
| php-loopback | desktop | login | repeat | 3 | 0 | 8 | 157 | 45758 | 13 |
| php-loopback | desktop | cashier-pos | first | 3 | 0 | 47 | 527 | 1068722 | 55 |
| php-loopback | desktop | cashier-pos | repeat | 3 | 0 | 51 | 390 | 142215 | 55 |
| php-loopback | desktop | stock-overview | first | 3 | 0 | 44 | 416 | 1184732 | 51 |
| php-loopback | desktop | stock-overview | repeat | 3 | 0 | 39 | 421 | 91526 | 51 |
| php-loopback | mobile | login | first | 3 | 0 | 542 | 4817 | 657087 | 13 |
| php-loopback | mobile | login | repeat | 3 | 0 | 11 | 1072 | 45758 | 13 |
| php-loopback | mobile | cashier-pos | first | 3 | 0 | 2971 | 9193 | 1069328 | 56 |
| php-loopback | mobile | cashier-pos | repeat | 3 | 0 | 54 | 3286 | 142215 | 56 |
| php-loopback | mobile | stock-overview | first | 3 | 0 | 1646 | 7641 | 1185338 | 52 |
| php-loopback | mobile | stock-overview | repeat | 3 | 0 | 40 | 1758 | 91526 | 52 |

First visits transferred 218,783 B for shared `style.css`. Bootstrap Icons and icon paths accounted for 89,783 B on login and 220,479 B on each Workspace. Stock Overview also loaded 206,069 B of Chart.js. Repeat visits reported zero transfer for these groups. No Content-Encoding was observed on loopback. The PHP server ignores Apache's conditional compression rules. These results establish no Apache or hosted compression behavior.

## Repeat locally

Use a disposable local MariaDB server, PHP with PDO MySQL and the repository Playwright installation with Chromium. Use a test account with create/drop rights on disposable databases. Set `DB_USER` and `DB_PASSWORD` for that account as needed. Run in a fresh PowerShell session from the worktree root.

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3307'
$env:PERFORMANCE_ROUNDS = '20'
$env:PERFORMANCE_OUTPUT = Join-Path $env:TEMP '519-run.json'
node src/backend/tests/page_load_performance_browser_test.js
```

Each completed round updates the output. The runner exits nonzero on any failed visit. Verify the completed round count before comparing revisions. This command prints the table above with median / nearest-rank p95 when at least 20 visits succeeded.

```powershell
@'
const { results } = JSON.parse(require('node:fs').readFileSync(process.env.PERFORMANCE_OUTPUT));
const groups = Object.groupBy(results, row => [row.environment, row.device, row.page, row.visit].join(' | '));
for (const [key, rows] of Object.entries(groups)) {
    const ok = rows.filter(row => !row.failure);
    const metrics = ['requestMs', 'usableMs', 'transferBytes', 'requests'].map(field => {
        const values = ok.map(row => row[field]).sort((a,b) => a - b);
        const n = values.length;
        if (!n) return '-';
        const median = (values[Math.floor((n-1)/2)] + values[Math.floor(n/2)]) / 2;
        return n < 20 ? median : median + ' / ' + values[Math.ceil(n * .95) - 1];
    });
    console.log('| ' + [key, ok.length, rows.length - ok.length, ...metrics].join(' | ') + ' |');
}
'@ | node
```

## Store LAN and isolated hosting

Both unavailable for this run. The historical Hosted Demo returned HTTP 403 during earlier exploration. No accessible isolated target or separate Store LAN client was available.

1. On each authorized isolated installation, match the revision, assets, disposable database contents, login roles and open Shift above. Restrict access to the test environment. Use unique temporary credentials, never the theme fixture's default password on a network. Recreate test sessions between device profiles.
2. Run Chromium from a separate LAN client against the test Store PC or from the same client against the isolated HTTPS host. Use the same page routes, viewport, throttling, first and repeat context sequence and assertions. For authenticated runs use a test-only copy of the runner pointed at the isolated origin with its temporary test accounts, replacing local server and fixture management. The built-in `PERFORMANCE_PUBLIC_URL` option only adds read-only login visits at the exact URL (include `/?login=1`). It never logs in remotely.
3. Record at least 20 pairs per screen and device for each revision, keeping each target in its own file. Capture actual Content-Encoding from the response headers, browser version, serving stack, origin, revision and any failures. Compare matched groups separately. Remove temporary accounts, disposable data and sessions after the run.
