# Administrator GCash Transactions — Requirements

## Summary

Bring the Activity Report summary, transaction history, and exports together in the GCash Transactions tab so administrators can review activity and save the corresponding records in one place.

## Problem framing

Administrators need to compare activity totals with individual exchanges and export the records they are reviewing. The current summary, transaction history, and CSV export are spread across separate views.

- An administrator reviewing today's activity can see the totals and transaction history together.
- An administrator investigating an exchange can narrow the list by search or exchange type and export every matching row.
- An administrator following up on an unfinished exchange can open it from Needs review.
- An administrator whose export fails can retry with the same filters.

## Users and scope

Administrator access applies to the report and exports. Existing GCash review permissions and actions continue to apply.

- Put the compact Summary at the top of the Transactions tab. Place Export in the upper-right corner of Summary and remove the Unresolved exchanges shortcut from the tab. Use the Generate Report export controls as the style reference.
- Keep Needs review as the entry point for viewing and opening unfinished exchanges. Its scope covers all cashiers and dates independently of the report filters.
- Use the applied reporting period, dates, and cashier for headline totals. Search and exchange type narrow the table and exported detail rows.
- Export all matching detail rows across pages. PDF includes the summary and details. CSV contains one row per transaction. Use the current GCash CSV fields and protections as the baseline. Keep GCash CSV available through Generate Report.
- Disable export when no rows match and explain the empty result. On export failure, show the error and let the administrator retry with the same filters.
- Use an Export menu with Export CSV and Print / Save as PDF. The printable GCash report shows the summary, applied filters, and all matching transactions. Saving or printing is a user action in the browser preview.
- Apply the preview-first PDF flow to Replenishment Queue and Operational Audit. Preserve each report's content, record scope, and permissions. The browser lets the user print, save as PDF, or cancel.

## Success criteria

The header and PDF show the same summary for an applied date and cashier scope. Both exports contain the same filtered detail rows, including rows beyond the first page. Needs review remains usable while report filters are applied. Closing checks in Sessions remains an entry point for reviewed closing differences. The three PDF actions let the user review the document before saving it.

## Decisions

- Use the existing Generate Report print behavior as the reference. The user approved the Export menu and browser print preview, then added Replenishment Queue and Operational Audit to the scope.
