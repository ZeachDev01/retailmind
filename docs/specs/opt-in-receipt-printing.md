# Cashier receipt printing

Automatic receipt printing is available per transaction in the local Cashier workspace.

- **Review sale before payment** offers **Auto-print receipt**, unchecked each time
  the review opens. It works for Cash, Card, and E-Wallet sales.
- Successful checkout shows **Payment completed** for three seconds and returns to
  the POS. If the cashier checked the box, the app starts printing the saved receipt
  once and includes the print status in the same notification. Failed checkouts do not print.
- Cash refund confirmation and GCash Cash In and Cash Out completion also offer
  **Auto-print receipt**, unchecked by default. Printing starts once after the
  transaction is saved.
- Checkout recovery, refresh, and receipt history use manual printing.
- **Print Receipt** remains available for retries, cancellation, or paper problems.
- Printing uses the current Register's 58/80 mm width. Printing failures never undo
  payment or refund; operators must reprint the saved receipt rather than repeat it.
- On a cashier PC configured for silent browser printing, either Print action sends the receipt
  to the default printer without confirmation. Otherwise the browser dialog opens.
  The website does not select or discover a printer or confirm physical output.

Setup and rollback: [Xprinter printing](../guides/xprinter-xp-58iid-setup.md).

On this cashier PC, use **RetailMind POS** for silent receipt printing and the
separate **RetailMind Reports** Desktop shortcut for reports with normal browser
print preview. The shortcuts use different Chrome profiles and require separate
sign-ins. Reports opened inside the POS window still print silently; a new tab or
pop-up in that profile does not restore print preview.

## Verification, 2026-11-12

- Passed: `npm run check`, changed PHP/JavaScript syntax checks, cashier checkout
  browser test, shared receipt dialog browser test, and 58/80 mm refund receipt
  browser checks. These simulate `window.print()`; they do not prove paper output.
- Full GCash suites stop before receipt tests on existing label expectations:
  `0 open` versus `All clear`, and `Not recorded` versus `—`.
- Refund completion integration is blocked by its fixture expecting a `branches`
  table absent from the current schema. Refund reprint's contract also fails its
  existing direct-GET assertions. Those unrelated fixtures were not changed.
- The user confirmed successful silent printing through Print Receipt in the
  dedicated RetailMind POS shortcut on 2026-11-12; see the setup guide.
