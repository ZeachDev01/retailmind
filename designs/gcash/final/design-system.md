# GCash Transactions and PDF preview — Design system

Use the existing [RetailMind design system](../../../docs/DESIGN.md). The preview styles apply its neutral workspace background, white panels, Action Blue, system typography, status colors, and control radii. [Transactions CSS](transactions.css) covers the export disclosure and its states. [Print CSS](../print-preview/print.css) covers this report's printable layouts.

- Use one Summary heading in the Transactions panel. Keep its applied date and cashier scope beside it. Use divided, tabular figures with six columns on desktop and two on phones.
- Keep Export in the upper-right of the summary and Apply filters as the primary action below it. The Export disclosure names the number of matching transactions and the two formats. Escape dismisses it and restores focus.
- Use 44px minimum tap targets on phones. Place result count with pagination and allow the table itself to scroll horizontally at narrow widths.
- Show a preparation message while building the report, an empty result message for no matches, and a retry action if preparation fails.
- Print on a white sheet with visible report identity, date/cashier summary scope, detail filters, and repeated table headings. Keep controls out of the printed pages.
