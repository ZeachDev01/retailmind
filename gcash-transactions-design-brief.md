# GCash Transactions and PDF preview — Design brief

RetailMind administrators need to compare GCash activity totals with transaction details and export the results from one place. The Transactions tab is the primary screen. Replenishment Queue and Operational Audit also need a preview before the user prints or saves their PDF.

## Approved model

Use the Generate Report interaction and visual conventions. Place the compact Summary above the Transactions filters and list, with an Export menu in its upper-right corner offering Export CSV and Print / Save as PDF. Keep pending exchange access in Overview · Needs review and reviewed closing history in Sessions · Closing checks.

## Design first

1. **Transactions** — Primary action is Apply filters. Show the summary, shared filters, matching count, and transaction results. The summary uses dates and cashier. The detail table and export rows also use applied search and exchange type.
2. **Export menu** — Primary action is choosing a format. CSV downloads every matching row. Print / Save as PDF opens the browser's print preview with the GCash summary, applied filters, and every matching row.
3. **Report and recovery states** — Show preparation, empty results, and failures. Disable export for zero matching rows and make retry available on failure. Canceling print returns to the same report context.
4. **Replenishment Queue and Operational Audit** — Apply Print / Save as PDF to the existing report action. Preserve the supplier summary and audit report contents, row scope, and permissions.

## UI constraints

- Use the existing RetailMind theme and Generate Report labels and controls. Keep copy plain and specific.
- Support desktop and narrow web layouts, keyboard access, visible focus, and accessible status feedback. Confirm the Transactions header and export controls fit without clipping on narrow screens.
- Keep printable tables readable across pages. The preview shows the report itself and uses browser controls for printing and saving.
- Keep the existing Generate Report CSV route and the receipt printing flows. The requirements for the report exports are in [GCash Transactions requirements](gcash-transactions-requirements.md).
