# GCash Transactions — UI progress

## Round 1 · Directions

[Compare the three HTML artboards](designs/gcash/round-1/index.html). The artboards use illustrative records and the existing RetailMind design system. Open an artboard full size to see the desktop layout. The Export disclosure shows the two approved actions.

- [A · Activity first](designs/gcash/round-1/a-activity-first.html) places a standalone Activity Report card above Transaction history.
- [B · Single report panel](designs/gcash/round-1/b-single-panel.html) ties the summary and history together under one panel border.
- [C · Compact ledger](designs/gcash/round-1/c-compact-ledger.html) puts the history controls first and displays the totals in a narrow strip above the filters.

The user picked B, then requested Export in the upper-right corner of the summary and less repetitive wording.

## Round 2 · Variations

[Compare the three variations](designs/gcash/round-2/index.html). Each uses one panel heading, **Summary**, with Export beside it. The Transactions tab already identifies the table. The result count moves to the pagination line and the filter keeps a short **Search** label.

- **A · Summary first** emphasizes the four amounts and presents completed exchanges and gross fees below them.
- **B · Compact summary** puts all six figures in one metrics grid on desktop and keeps the filters close to the summary.
- **C · Amounts and fees** groups cash-in and cash-out under the completed-exchange count and splits gross fees into cash and wallet components.

The user picked B. The [selected Transactions artboard](designs/gcash/final/transactions.html) uses sample records.

## Round 3 · Critique

- High — Make both Export actions keyboard focusable, support Escape, and restore focus to Export on dismissal.
- High — Show preparing, empty, and failed export states. Use a disabled Export button with an empty result, and offer retry with the same scope on failure.
- Medium — Identify the scope of the summary and show the total number of matching rows inside the Export menu, where it helps the format decision.
- Medium — Give row actions and pagination controls 44px touch targets on phones and use documented RetailMind radii on the selected artboard.

The user approved all four fixes. [Review the updated Transactions artboard and export states](designs/gcash/final/index.html).

## Round 4 · Design system

[GCash usage rules](designs/gcash/final/design-system.md) apply the existing RetailMind system to the summary, export disclosure, and printable report.

## Round 5 · Printable report

[Compare the three GCash printable layouts](designs/gcash/print-preview/index.html). The user picked [A · Report table](designs/gcash/print-preview/a-report-table.html) and approved implementation. The printable layout uses one row per matching exchange and repeats the table headers across pages.

## Implementation

- [GCash Overview](src/frontend/components/administrator/gcash_overview.php) puts B's Summary and Export in Transactions. Needs review opens pending exchanges and Sessions keeps Closing checks.
- [GCash print report](src/backend/app/Views/gcash/print_report.php) implements A and uses the same export scope and fields as Generate Report.
- Replenishment Queue and Operational Audit use the [shared print preview](src/frontend/assets/js/report-print-preview.js) and retain their existing report data.
