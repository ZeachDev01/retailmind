# Concurrent use before #516

On 2026-12-20 the Cashier's quote failed in **20 of 20** attempts while an Inventory Manager saved stock for a different Product. All 60 Stock Overview reads during checkout, Cash Refund and Cash-In returned committed stock. The held transactions force overlap. These results do not estimate how often operators will collide.

## Loopback results

The application ran at `9a8f55c1` on Windows 11 Pro, Core i5-1235U, Node 26.1.0, PHP 8.5.1 CLI servers and MariaDB 10.11.16. The client used unthrottled loopback HTTP, without Apache or browser rendering. Other local tests were running. Entries show median / nearest-rank p95 milliseconds for 20 requests per condition. Five-account rows use the repeat round unless labeled cold.

| Initial workload | 1 Product, five accounts | 2,000 Products, solo | 2,000 Products, pair | 2,000 Products, five accounts |
| --- | ---: | ---: | ---: | ---: |
| Unchanged catalog | 45.75 / 69.8 | 67.05 / 102.5 | 64.4 / 86.1 | 58.1 / 73.1 |
| Stock Overview | 26.25 / 60.4 | 56.8 / 90.8 | 62.8 / 69.4 | 63.2 / 72.6 |
| Administrator, cold | 133.05 / 177 | 1146.05 / 2013.3 | — | 753.05 / 1212.4 |
| Administrator, repeat | 66.85 / 92.9 | 64.45 / 89.3 | — | 49.95 / 56.5 |
| Inventory Valuation | 80.35 / 109.7 | 102.75 / 191.9 | — | 55.75 / 68 |
| Super Administrator | 85.55 / 118.8 | 651.1 / 987.8 | — | 673.35 / 812.2 |

- [HTTP and notification samples](../verification/evidence/http-before.jsonl) include 3,120 successful timed GETs, 20 failed quote POSTs (HTTP 409, 27.75 / 32.7 ms), and 40 successful notification passes. No refused writes or unknown outcomes occurred in this read experiment. Changed snapshots and login are checked outside timing. Unexpected errors abort the run. Discard incomplete output.
- After 2,000 Products, the Super Administrator's five-account repeat median was 632.25 ms after checkout, 697.2 ms after a price edit and 592.4 ms after receiving. With limited history it was 646.6 ms and with an approved model it was 61.35 ms. The separate low-stock and expiry notification pass after checkout took 32.9 / 104.6 ms with one Product and 31.3 / 39.9 ms with 2,000.
- [Mixed HTTP samples](../verification/evidence/mixed-before.jsonl) show Stock Overview during checkout at 27.6 / 39.8 ms, refund at 26.55 / 36.5 ms and Cash-In at 28.25 / 33 ms. Reads saw 10, 9 and 10 pieces respectively. At completion the fixture held 10 pieces, 21 sale receipts, 20 refund receipts, ₱125 drawer cash, ₱3,200 service cash and ₱3,000 in the wallet.
- [Service confirmation times and reconciliation](concurrent-save-baseline.md) cover ordinary write contention, backup capture, manual retry and payment recovery separately. Timing a blocked transaction in the overlap experiment would include time waiting for the reader.
- Interpret tails cautiously. The one-Product limited-history repeat in round 13 exceeded 3.8 seconds across four routes, and round 14 reached 14.6 seconds on the Super Administrator dashboard. The shared slowdown and some solo medians exceeding five-account values warrant repeating on a quiet machine before setting budgets. Every sample is retained.

## Repeat locally

Use an isolated MariaDB server with database create/drop permissions, the repository's Node dependencies and PHP with PDO MySQL. From the repository root in PowerShell, run the following commands for **each** revision in a fresh output directory. Use unique filenames per run. Leave test mail, payment and external delivery disabled.

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3307'
$env:PERFORMANCE_ROUNDS = '20'
$env:RUN_DB_TESTS = '1'
git rev-parse HEAD
node src/backend/tests/concurrent_use_http_test.js > http.jsonl
node src/backend/tests/concurrent_use_http_test.js --mixed > mixed.jsonl
php src/backend/tests/concurrent_save_integration.php > saves.json
```

Each size uses a fresh disposable database, session directory and cache directory. Five separate PHP processes and Playwright request contexts authenticate once each. The Cashier sends the previous ETag and checks for an empty 304. The Inventory Manager alternates pages 1 and 2 of 15 rows when available. The other three accounts are an Administrator, another Inventory Manager filtering valuation to Product 1, and a Super Administrator. The pair uses only the first two. Each group starts requests together and waits for all responses. Each cold round invalidates the Store dashboard cache first. Repeat immediately follows without invalidation. The platform dashboard has no corresponding persistent cache.

Start with one batch of ten pieces per Product, one same-day recorded sale, an open shift and an open fiscal period. Run every workload solo, the pair, then all five. Sell eight pieces at ₱25, change the fixture price to ₱26, then receive eight pieces at ₱3. After each change, validate the full catalog and repeat all groups. The original run measured only five accounts after the sale and price edit. The [integrated report](../verification/concurrent-use-516.md) includes separate solo and paired runs for those phases. With 2,000 Products, hold a receipt of one piece of Product 2 before each commit while the authenticated Cashier reviews Product 1. Verify Product 2 increases by exactly one each time.

For the history variant, move the seed sale three days back, import sales five days back, set the first batch to expire in five days and the second to expired with missing cost. Clear Product 1's catalog cost. Repeat five, then approve the fixture model and repeat five again. The separate `--mixed` run uses a fresh one-Product database. A Cashier service worker pauses just before each commit while the authenticated Inventory Manager reads Stock Overview. Both processes must complete for samples to count.

## Store LAN and isolated hosting

Both environments were **unavailable**. No live Store, payment provider or historical demo was contacted. Collect each environment separately.

1. Use an authorized isolated test deployment with the same application revision, PHP and database versions, migrations and clock. Disable outbound integrations. Restrict access to test clients. Use normal application routes with at least five concurrent PHP workers. Keep fixture scripts outside the public document root.
2. On the test server select a new database name matching `retailmind_theme_test_` plus 12 random hex digits. Run `php src/backend/tests/support/theme_fixture.php create <database>`, then `php src/backend/tests/support/theme_fixture.php concurrent_catalog <database> <size> 20`. Point only the isolated application at that database. Use the same private cache directory for the application and fixture commands. Never log passwords or cookies.
3. From another Store LAN device, then independently from the hosted test client, replay the [runner's routes and assertions](../../src/backend/tests/concurrent_use_http_test.js) against the isolated URL. The bundled command always starts loopback servers. For remote runs use five independent client contexts and the application's actual login path, CSRF fields and HTTPS cookies. Keep the same account order, grouping, 20 rounds, cache invalidation and fixture actions on the server. For held commits wait for the worker's marker before sending the read, then write `commit` and a newline after the response. Run the save benchmark on the server separately.
4. Record version, client/server placement, network latency, bandwidth, TLS, compression, worker count and cache settings. Use identical conditions for before and after. Keep unthrottled HTTP separate from browser runs at desktop 1440 × 900 and mobile 390 × 844, 150 ms latency, 200,000 B/s down, 93,750 B/s up and 4× CPU slowdown. Record first and repeat usable input, bytes and request counts.
5. Save raw samples by environment, revision, size, phase, role and outcome. Compare equal-sized successful groups and separately report refusals, failures, unknowns and reconciled totals. Stop traffic and run `php src/backend/tests/support/theme_fixture.php cleanup <database>` for each disposable database. Remove isolated sessions and caches.
