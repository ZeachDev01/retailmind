# GCash Transactions and PDF preview — UX brief

## Decision

The user chose option B, the Generate Report flow. Export sits beside Summary at the top of GCash Transactions and offers Export CSV and Print / Save as PDF. A browser print preview lets the user review the full printable report and choose to print, save, or cancel. Replenishment Queue and Operational Audit adopt the same preview-first behavior for their existing PDFs.

Option A delivered a direct PDF download. Option C added an in-app confirmation step before the format choice. The selected flow gives the user a preview and follows an interaction already used in RetailMind.

## Journey and flows

| Stage | Goal and action | What the user needs to see | Recovery |
| --- | --- | --- | --- |
| Review GCash activity | Open Transactions and apply the reporting period, dates, cashier, search, and exchange type | Date/cashier totals and the filtered list in one place. The matching count covers all pages. | Keep filter values visible when there are no matches or a load fails. |
| Export CSV | Open Export and select Export CSV | Download every detail row matching the applied filters. Keep the existing CSV fields and protections. | Explain an empty result. After an export error, offer retry with the applied filters. |
| Preview GCash PDF | Open Export and select Print / Save as PDF | Preview the report with the summary, applied filters, matching count, and every matching transaction. State the summary's date/cashier scope and the details' search/type scope. | Cancel returns to the current list. If report preparation fails, explain the error and let the user retry with the same filters. |
| Follow up on unfinished exchanges | Open Overview, then Needs review | Pending exchanges across dates and cashiers, regardless of report filters | Retain the existing review drawer, actions, and error state. Sessions still provides Closing checks history. |
| Preview a supplier summary or audit report | Select the PDF action in Replenishment Queue or Operational Audit | Preview the same document content and record scope the page currently exports | Preserve the page context after cancel. On preparation failure, show an error and allow retry. Existing report permissions still apply. |

## Screen inventory

| Screen or state | Role | Primary action | Content priority |
| --- | --- | --- | --- |
| GCash Transactions | Key | Apply filters | Summary with Export in the upper-right, applied filters, transaction rows, and matching count with pagination. |
| GCash Export menu | Supporting | Choose format | Export CSV and Print / Save as PDF. Give a clear disabled state when there are no matching rows and prevent duplicate submissions during preparation. |
| Print preview | Key | Print or save the report using browser controls | Report identity, scope, summary when applicable, readable data pages. Support cancel and return to the source page. |
| Empty or failed export | Supporting | Adjust filters or retry, according to state | Explain why the export is unavailable. Retain applied filters on failure. |
| Overview · Needs review | Supporting | Open pending review | Existing store-wide pending categories and counts. |
| Replenishment Queue and Operational Audit | Supporting | Preview the existing PDF report | Keep the action in its existing report context. Preserve the data and access rules for each report. |

The GCash Transactions tab is the screen to design first. It brings together the totals, filters, results, and export choice that drive the report flow.

## UX principles

- Show the matching count in the export disclosure and with pagination.
- Name the scope of totals and detail rows when they differ.
- Give users control over when a PDF is saved or printed.
- Keep error and empty messages plain and give users a way to recover in context.
