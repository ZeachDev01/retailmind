# Checkout concurrency baseline (#518)

On 2026-12-20, both tests at `9a8f55c1` failed during setup with MariaDB error 1146 on the removed `branches` table. With the fixtures corrected and checkout code unchanged, five runs of each test passed on Windows with PHP 8.5.1 and loopback MariaDB 10.11.16.

| Scenario | Observed in all five runs |
| --- | --- |
| Two Registers, one sealed 12-piece Sales Pack | One sale, one receipt and one movement of −12 pieces. The other Cashier saw zero available. Inventory, batch quantity, sealed packs and loose pieces ended at zero. |
| Two confirmations of one resumed Held Sale | Both returned the same sale. One receipt for ₱50, one completed Held Sale and one movement of −2 pieces left eight. The Cashier recovered the original receipt after shift closure. Another Cashier could not recover it. |
| Trigger failure on the checkout attempt insert, before commit | No second sale, line, receipt, movement or attempt remained. Stock stayed at eight and the Held Sale stayed resumed. After removing the trigger, an explicit retry succeeded. |

## Repeat locally

Use a disposable local MariaDB server and a test account that can create and drop databases and triggers. Set `DB_USER` and `DB_PASSWORD` for that account. Run from the repository root in a fresh PowerShell session with PHP CLI, PDO MySQL and `proc_open` available.

```powershell
$env:DATABASE_ENV = 'local'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:RUN_DB_TESTS = '1'
$env:RUN_CHECKOUT_DB_TESTS = '1'
1..5 | ForEach-Object {
    php src/backend/tests/pack_last_pack_concurrency_integration.php
    if ($LASTEXITCODE) { throw "Last-pack race failed" }
    php src/backend/tests/checkout_attempt_integration.php
    if ($LASTEXITCODE) { throw "Checkout attempt failed" }
}
```

Each script creates and drops a random database. Both workers review their quotes on separate connections and wait for the parent to release them together. The recovery check calls the service directly after a committed sale. It does not simulate an interrupted HTTP connection.

## Interrupted payment verification (#520)

With the same flags on loopback port 3307, `node src/backend/tests/pos_idempotent_checkout_browser_test.js` interrupted the authenticated checkout response after the server committed. The Cashier checked the payment after shift closure and opened the original receipt. Reposting the same request left one new sale and nine of ten pieces. In a separate unresolved case, two empty lookups kept payment blocked. Explicit cancellation after confirming no payment was outstanding blocked a delayed POST. The transaction test also checked rollback from a separate connection.

The [service baseline](concurrent-save-baseline.md) and local rerun used 20 rounds of `php src/backend/tests/concurrent_save_integration.php`. Values are median / nearest-rank p95 in milliseconds. Other tests shared the machine.

| Outcome | Before | After |
| --- | ---: | ---: |
| Successful manual checkout | 59.65 / 254.10 | 51.86 / 84.27 |
| Recovery of a committed payment | 0.43 / 0.70 | 0.53 / 0.77 |
| Busy checkout | 2224.68 / 2690.40 failure | 4.86 / 6.03 refusal |

The rerun had 20 confirmed checkouts, 20 successful recoveries, 20 busy refusals, 20 separate backup pauses, zero unexpected failures and zero unresolved service results. The small increase in recovery time occurred on the unchanged read path. The browser's deliberately unresolved case is excluded from these timings. All reconciliation checks passed, including 21 sale receipts with the seed sale, 20 refunds, 50 pieces and ₱125 in the drawer.
