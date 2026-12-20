# Service confirmation times before #516

Windows, PHP 8.5.1 CLI, loopback MariaDB 10.11.16, production code at `9a8f55c1`. Other local test processes were running. Repeat with a disposable server using `DB_HOST=127.0.0.1`, `DB_PORT=3307`, `RUN_DB_TESTS=1` and `php src/backend/tests/concurrent_save_integration.php`. The runner opens a fiscal period around today (the initial run used the fixture's open 2026 period).

Each of 20 rounds holds an ordinary write on a separate connection, then a BackupCoordinator capture, then releases both for a manual retry. Times cover the service call including synchronous notification work. No HTTP transport or rendering. A raw lock exception counts as a failure even when rollback can be verified. A handled busy notice counts as a refusal. Unknown outcomes were zero. No operation saved during refusal.

| Workflow / condition / outcome | n | Median ms | p95 ms |
| --- | ---: | ---: | ---: |
| checkout/busy/failure | 20 | 2224.68 | 2690.40 |
| checkout/capture/paused | 20 | 4.03 | 11.44 |
| checkout/retry/success | 20 | 59.65 | 254.10 |
| recovery/committed/success | 20 | 0.43 | 0.70 |
| refund/busy/failure | 20 | 3.71 | 6.67 |
| refund/capture/paused | 20 | 3.83 | 36.53 |
| refund/retry/success | 20 | 28.04 | 69.70 |
| cash-in/busy/refused | 20 | 2262.98 | 2549.72 |
| cash-in/capture/paused | 20 | 3.15 | 7.00 |
| cash-in/retry/success | 20 | 14.63 | 85.98 |
| receiving/busy/failure | 20 | 6.09 | 15.23 |
| receiving/capture/paused | 20 | 5.36 | 13.42 |
| receiving/retry/success | 20 | 59.76 | 309.96 |

[Raw samples](../verification/evidence/saves-before.json) use nearest-rank p95. The fixture starts with one ₱25 sale, ten pieces, ₱100 in the drawer, ₱1,000 service cash and ₱5,000 in the wallet. The Cashier made 20 additional sales at ₱25 and refunded all 20 as Restockable. Each recovery returned its original sale. The Inventory Manager received 40 pieces. All checks passed with 21 sale receipts, 20 refund receipts, 50 pieces, ₱125 drawer balance, ₱3,200 service cash and ₱3,000 wallet balance after 20 Cash-Ins of ₱100 with ₱10 fees.
