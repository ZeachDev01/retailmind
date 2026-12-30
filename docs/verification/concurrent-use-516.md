# Store performance and reconciliation · #516 / #533

**Windows loopback only.** Use the [full comparison](evidence/comparison.csv) for every condition. Each row gives the outcome, count, median and nearest-rank p95 for 20 trials per revision. Other outcome counts are zero. Negative percentage changes mean smaller medians. A blank percentage indicates a zero baseline or a changed outcome. Times below are milliseconds. Tests shared a machine with other work. Keep outliers and repeat on a quiet Store PC before setting targets.

## Working together

For 2,000 Products the biggest improvements were fresh Store dashboards and platform dashboards during Forecast Cold Start. Stock Overview also improved at all three account counts. Five-account catalog, cached Store dashboard and valuation requests slowed. The table shows the initial HTTP median / p95. Five accounts use the repeat round except for the fresh dashboard.

| Workload | Solo before → after | Pair before → after | Five before → after |
|---|---:|---:|---:|
| Unchanged catalog | 67.05 / 102.5 → 71 / 87.7 | 64.4 / 86.1 → 76.35 / 116.1 | 58.1 / 73.1 → 123.25 / 171.3 |
| Stock Overview | 56.8 / 90.8 → 31.25 / 39.3 | 62.8 / 69.4 → 28.6 / 41.3 | 63.2 / 72.6 → 45.7 / 65.9 |
| Administrator, fresh | 1146.05 / 2013.3 → 113.5 / 204 | — | 753.05 / 1212.4 → 206.8 / 372.8 |
| Administrator, cached | 64.45 / 89.3 → 53.05 / 78.9 | — | 49.95 / 56.5 → 100.95 / 149.1 |
| Inventory Valuation | 102.75 / 191.9 → 77.15 / 108 | — | 55.75 / 68 → 119.9 / 172.2 |
| Super Administrator | 651.1 / 987.8 → 85.1 / 105.2 | — | 673.35 / 812.2 → 137.9 / 241.3 |

With one Product, all six five-account medians increased. Catalog requests rose from 45.75 to 91.2 ms and valuation from 80.35 to 177.9 ms. The slowdown spans unrelated routes even at the smaller catalog size, while solo valuation and cached Store dashboard requests improved at 2,000 Products. The shared machine and different background workloads prevent attributing those changes to the application alone.

**Five-account retest.** With 2,000 Products, all 200 requests per revision succeeded. Repeat medians reversed direction for catalog (85.75 → 63.55), cached dashboard (62.6 → 53.4) and valuation (81 → 68.8). Other tasks ran during the baseline, so these three changes remain inconclusive. Stock Overview (86.4 → 27.9), fresh Store dashboard (1228.5 → 115.25) and platform dashboard (1092.85 → 77.2) improved in both runs. For the CSV rows labeled `http-retest`, use the `4eca94be` HTTP runner on `33db0204` then `4eca94be`, invoking only `run(2000)` and replacing the initial measurement with `await measure('initial', [five]); return;`.

**All 20 quote reviews succeeded during unrelated receiving** at 53.45 / 71.7 ms. Before, all 20 failed with HTTP 409 at 27.75 / 32.7 ms. Each delivery increased the unrelated Product by one piece. Both revisions completed 3,120 timed GETs and 40 notification passes with zero refusals, failures or unknowns in those groups.

**After writes.** The additional `http-post` rows cover 720 successful solo and paired GETs and 40 notification passes per revision. With 2,000 Products and two accounts, Stock Overview medians fell from 107.45 to 30.2 ms after a sale and from 71 to 26.6 ms after a price edit. Solo valuation after a price edit rose from 58.1 to 67.3 ms while p95 fell from 88.3 to 77.8 ms. Its median fell after the sale, so the direction varied by phase. A separate correctness run confirmed the first dashboard visit showed ₱225 gross sales before any manual cache reset.

To reproduce these additional rows, use the `4de05c36` HTTP runner in `33db0204` and `4de05c36` with each revision's own fixtures. Omit the initial timed group, pass `all.slice(0, -1)` to both sale and price measurements and return immediately after the price measurement. Both runs shared the machine with browser tests.

After the sale, price edit and receiving, five-account repeat catalog medians remained 35–89% higher, cached dashboard medians 49–91% higher and valuation medians 59–98% higher at 2,000 Products. The catalog reflected two pieces at ₱25, two at ₱26 and ten at ₱26 respectively. Recorded valuation was ₱6, ₱6 and ₱30. Cold Start improvements persisted with imported and recorded history, multiple batches, expiry and missing cost (platform median 646.6 → 139.25). With an approved model, the platform already skipped history work and slowed from 61.35 to 88.2. The separate alert pass rose from 32.9 to 40.8 with one Product and fell from 31.3 to 29.9 with 2,000.

Stock Overview read the last committed quantity in all 60 overlaps per run. During checkout, refund and Cash-In it showed 10, 9 and 10 pieces respectively. Medians increased from 27.6 to 30.1, 26.55 to 30.75 and 28.25 to 32.95. All three tails increased too. The mixed run ended with ten pieces and the same sales, refunds and balances as below.

## When the Store cannot save

Times cover a service call through confirmation, including synchronous alerts. A separate connection held the ordinary lock or backup capture. Before, checkout, receiving and refunds surfaced lock errors (60 failures) and Cash-In refused 20 times. After, **all 80 busy attempts returned confirmed refusals**. Each run had 80 separate backup pauses, 80 successful manual retries, 20 successful payment recoveries and zero unknown outcomes. No writes survived a refusal or pause.

| Workflow | Before busy median / p95 | After busy median / p95 | After backup pause median / p95 | After successful retry median / p95 |
|---|---:|---:|---:|---:|
| Checkout | 2224.68 / 2690.4 | 8.83 / 13.07 | 8.87 / 10.84 | 71.47 / 92.53 |
| Stock Receiving | 6.09 / 15.23 | 8.46 / 10.39 | 8.7 / 11.58 | 69.91 / 76.1 |
| Cash Refund | 3.71 / 6.67 | 7.48 / 8.81 | 6.87 / 8.56 | 34.5 / 42.08 |
| GCash Cash-In | 2262.98 / 2549.72 | 6.75 / 10.71 | 6.45 / 8.21 | 18.44 / 20.95 |

Successful retries took 17–26% longer at the median, despite lower p95s. A back-to-back retest of `33db0204` and `39a36e2f` reversed that direction across all four (39–45% shorter medians). Treat successful save speed as unresolved. The consistent benefit is knowing when to retry.

**Reconciliation passed.** From ten pieces, 20 sales and 20 restockable refunds cancelled out, then receiving added 40 pieces for 50 total. Including the seed sale there were 21 sale receipts, 20 refund receipts covering ₱500 and ₱125 in the drawer. Twenty ₱100 Cash-Ins with ₱10 fees left ₱3,200 service cash and ₱3,000 in the wallet. Each recovered attempt matched its original sale.

## First visit on throttled mobile

| Screen | Before usable median / p95 | After usable median / p95 | Median bytes before → after |
|---|---:|---:|---:|
| Login | 4400.5 / 4929 | 4464.5 / 5798 | 657087 → 370911 |
| POS | 6832 / 9862 | 11510 / 16523 | 1069328 → 948036 |
| Stock Overview | 6663.5 / 9367 | 9543.5 / 13014 | 1185338 → 1064073 |

All 240 visits per revision passed. The integrated build transferred fewer bytes on first visits. The loopback server sent no compressed responses. Mobile request counts stayed at 13, 56 and 52 respectively. **The controls took longer to accept input.** First POS document time fell from 2990 to 2710 ms, but DOM readiness rose from 5603 to 8768 ms. Stock Overview showed the same pattern, with document time falling from 1647 to 1304.5 ms and DOM readiness rising from 5690 to 7272.5 ms.

Warm mobile input medians also rose, from 495.5 to 1343 ms for login, 1813.5 to 4257.5 ms for POS and 1216.5 to 3133 ms for Stock Overview. Desktop medians rose across all six conditions. The [earlier browser-only change](evidence/page-load-532.json) at `16ddb4e6` reached 2497 ms for first mobile login and 6826 ms for POS. Those results predate the integrated changes. The runs shared a machine with other work, including concurrent database benchmarks during early integrated rounds. The results establish transfer savings but do not establish a speed gain.

A [three-round baseline rerun](evidence/page-load-control.json) immediately after the integrated run passed all 36 visits. First mobile input medians on the unchanged baseline rose to 5879 ms for login, 8636 ms for POS and 9525 ms for Stock Overview. This suggests conditions changed between runs. The integrated POS median was still 2874 ms slower than this small control. Repeat under controlled load before attributing the difference. Three samples per condition are insufficient for p95.

## Database work

At 2,000 Products, median SELECTs per Forecast Cold Start check fell from 2,002 to 3 (1215.9 to 8.23 ms). A fresh Administrator dashboard fell from 2,048 to 38 SELECTs. The [intermediate profile](evidence/post526.jsonl) at `f7af88dd` already measured 49 after forecasting changed. With one Product, the first fresh dashboard used 51 SELECTs before and 40 after. The medians were 49 and 38. A cache hit still used zero SELECTs but rose from 0.05 to 1.33 ms with account checks. Post-sale stock alerts fell from 45 to 38 SELECTs at both sizes. These counts use MariaDB session `Com_select` around isolated calls.

## Correctness checks

- POS and transaction checks passed for a final Sales Pack (one sale, receipt and deduction), duplicate submission, changed quote and Register validation, rollback before commit and recovering a lost response after Shift closure. An unrelated Cashier cannot retrieve that sale.
- POS, delivery scan, refund receipt and GCash browser checks exercised retained input, no automatic replay and deliberate retry. Batch receiving, concurrent refund limits and GCash custody checks passed. The handover browser test used a ₱100 Cash-In. Chromium showed a ₱10 fee and the retry saved exactly one exchange, adding ₱110 to service cash and deducting ₱100 from the wallet.
- Backup capture produced a separate pause. The migrated 84-table backup check passed. Manual writes resumed after release. Restore protection remains in place.
- Catalog UI, pricing, ETag and offline lookup checks passed, including the stale refresh warning and explicit refresh control.
- Stock Overview and valuation checks passed for page selection, expiry and scoped cost totals. Forecast eligibility and dashboard checks passed. Checkout survived notification failure and routing and expiry checks passed.

## Reproduce

Use the [HTTP and mixed procedure](../research/concurrent-use-http-baseline.md), [save procedure](../research/concurrent-save-baseline.md) and [browser profiles](../research/browser-performance-baseline.md). The application baseline was `9a8f55c1`. The before database profile used `33db0204`. The 2026-12-30 HTTP run used `4b1a2ae9` (application at `4eca94be`) with other tests on the same MariaDB server in separate disposable databases. Mixed, service and database profiles after used `39a36e2f` before the final POS catalog change. The 20-round Chromium 156 runs compared `0eb49eeb` and `4de05c36` with background tests running.

Use `33db0204` for the baseline HTTP and save runners, which contain the fixtures and unchanged application from `9a8f55c1`. Copy [the profile script](../../src/backend/tests/concurrent_read_profile.php) and [its cache helper](../../src/backend/tests/support/isolated_dashboard_cache.php) to the same paths in each older revision before profiling. Each profile creates a private cache directory. Use a disposable local database server. The comparison command reads the retained [evidence](evidence/) with Node 26.

```powershell
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3307'
$env:RUN_DB_TESTS = '1'
$env:PERFORMANCE_ROUNDS = '20'
php src/backend/tests/concurrent_read_profile.php
# From the report revision, regenerate the CSV from the retained samples.
node docs/verification/evidence/compare.cjs > comparison.csv
```

To repeat the correctness checks, keep the same disposable server and run the following from the integrated revision. The browser checks need Playwright Chromium. Each test must complete without skips.

```powershell
$env:RUN_CHECKOUT_DB_TESTS = '1'
$env:RUN_REFUND_DB_TESTS = '1'
node src/backend/tests/concurrent_use_http_test.js --stock
if ($LASTEXITCODE) { throw "Stock Overview" }
foreach ($name in @("pos_idempotent_checkout", "checkout_quote", "stock_receiving_scan", "refund_completion", "gcash_handover", "pos_pricing_readiness", "pos_offline_scan")) {
    node "src/backend/tests/${name}_browser_test.js"
    if ($LASTEXITCODE) { throw $name }
}
foreach ($name in @("pack_last_pack_concurrency", "checkout_attempt", "checkout_quote", "cash_refund_concurrency", "database_backup_workflow")) {
    php "src/backend/tests/${name}_integration.php"
    if ($LASTEXITCODE) { throw $name }
}
$db = "retailmind_theme_test_" + [guid]::NewGuid().ToString("N").Substring(0, 12)
php src/backend/tests/support/theme_fixture.php create $db > $null
if ($LASTEXITCODE) { throw "GCash fixture" }
try {
    php src/backend/tests/gcash_custody_race_integration.php $db
    if ($LASTEXITCODE) { throw "GCash custody" }
} finally {
    php src/backend/tests/support/theme_fixture.php cleanup $db
}
```

**Store LAN** lacked a separate test client. **Isolated hosting** lacked an accessible deployment. Neither has measurements. Follow the linked LAN and hosted procedures with the same revisions, independent sessions, fixtures, roles, workers and network profiles. Save each environment separately. No production traffic or live transactions.
