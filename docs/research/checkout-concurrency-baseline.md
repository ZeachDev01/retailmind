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
