---
version: 1
slug: "src-frontend-components-report-stock-receiving-php"
primary_target: "src/frontend/components/report/stock_receiving.php"
related_targets: ["src/frontend/assets/css/stock-receiving.css","src/frontend/assets/css/reports.css"]
---

# Stock Receiving

Mode: Operate. Inventory Managers scan/search, enter delivered quantities, review and save once. Preserve the existing RetailMind shell, tokens, product identity, replacement links, encrypted recovery and stock transaction boundaries.

## Direction contract

THESIS: Variant A keeps selection and quantity entry in one editor; Review is the only separate stage.

OWN-WORLD: Existing navy navigation, Action Blue controls, semantic states, system UI typography and compact bordered work panels.

STORY: Add to delivery selects a product. Inline quantities calculate accepted base units. Save receiving & update stock commits only after Review.

FIRST VIEWPORT: Searchable catalog on the left and compact product rows on the right. One product can open for quantity, lot/expiry and batch editing, with receipt details and Review below. Narrow screens stack these areas. Focus moves to the visible quantity after a completed scan; rescans retain values.

FORM: User-selected split catalog within the established interface. seed: none (user-selected direction).

FINISH: Record the finish review and verification here. This ordinary extension preserves docs/DESIGN.md and .impeccable/design.json; it introduces no shipping rasters.

## Verification

Focused coverage and limitations: docs/verification/inline-receiving-479.md. No new global tokens, dependencies or shipping image assets.

## Documented extension — #479

The finished editor retains the incumbent navy shell, Action Blue interaction, semantic stock states, system UI typography, theme surfaces, bordered panels and quiet depth. The composition extends the existing receiving surface rather than changing the visual system: catalog and delivery lines share the desktop editor, receipt details follow the lines, and Review remains separate. Batch / lot and expiry stay visible together on desktop and stack on narrow screens.

Compared against docs/DESIGN.md, the implementation and captures preserve the established typography, material and worksurface language. No visual-system drift was identified at this surface scope. Independently reviewed evidence: output/issue-479/editor-1440-light.png, editor-1440-dark.png, editor-600-light.png and editor-390-dark.png. The date-icon contrast finding was resolved by correcting capture theme setup to mirror production theme.js, including color-scheme; the corrected dark capture shows a readable calendar icon. The finish reviewer confirmed that finding resolved.

The verification note records functional/browser coverage and the physical-scanner/device limitation. This documentation pass checked the source and captures; it did not rerun that suite. Captures are verification evidence, not shipping assets. The 1,001-product fixture produces a long stacked catalog on narrow screens; scan focus moves to the visible quantity as specified, but physical-device operation remains unverified.

## Independent batches — #480

Each product has one group with a calculated accepted total and independent batch rows. Add another batch uses the existing secondary action and form controls. Review lists each batch and offers Current product cost only when known costs differ. Group headings, dividers, system typography, theme surfaces and focus treatments extend the incumbent interface without changing global tokens or assets. Desktop/narrow light/dark captures and functional verification are recorded in `docs/verification/independent-receiving-batches-480.md`; evidence is under ignored `output/issue-480/`.

## Code recovery — #481

An inline recovery section below scan status uses the existing form typography, secondary actions, theme border and Action Blue focus. Unknown codes require explicit packaging classification; existing cartons show saved-size confirmation with base-unit and configuration recovery. Native radio labels keep 44px targets, actions wrap on narrow screens, and programmatic focus remains visible. No global tokens, dependencies or shipping assets were added. Final 1440px/dark and 390px/light confirmation captures were inspected against the incumbent system; classification coverage also includes both themes and reduced motion. Verification, independent review fixes, the failed TestSprite status and device limits are recorded in `docs/verification/receiving-code-recovery-481.md`; captures are under ignored `output/issue-481/`.

The barcode recovery panel now highlights the status and scanned value, aligns the packaging options, and groups the actions in one footer. The footer wraps as the catalog narrows, and the narrowest panels stack the radio labels. Create product uses the shared primary button in both themes. Chromium checks covered keyboard selection, 44px targets, and overflow at 320–1920px in both themes. Captures are under ignored `output/issue-481/refined-*.png`.

## Compact delivery lines

Each product row keeps the entered quantity and accepted total visible when folded. Multiple batches show their count and accepted total. The open editor keeps lot and expiry together below quantity. Missing or invalid quantity stays visible on the row, and opening it takes staff to the field that needs attention. Scanning or adding opens the corresponding product, and folding a row retains its batch entries.

Playwright checks quantity summaries, keyboard focus, retained inputs, reordering, and viewport fit. Compact-row captures are under ignored `output/playwright/stock-receiving/`. The existing receiving and rescan flow passed [TestSprite](https://www.testsprite.com/dashboard-v3/o/5ab7f0fd-df67-5a25-8d50-cf950137b75b/projects/abe16d0b-21f0-432e-8a86-72b1436c42fe/test-cases/86af457c-c7b6-40b8-ac12-7d222e6053b5).

### Recent batches

The selected product shows its five most recently saved batches below the first batch's Purchase cost section, which follows the draft batch number and expiry date. The table shows Batch number and Expiry date, with the earliest expiry first and batches without an expiry date last. Batch numbers start at 01 for each product and follow saved batch creation order. A new delivery with the same expiry date gets its own batch number. Show more loads the full list and Show less restores the preview.

Playwright verified the preview, full list, keyboard activation, and tablet and phone layout. Inspected desktop light and phone dark captures are under `output/playwright/stock-receiving/`.

Add to delivery and Add another batch display a read-only Draft batch number beside Batch expiry date (optional). Each draft previews the next number for that product. Existing draft supplier lots remain part of the saved record. Saving confirms the batch number against the latest saved history.

## Compact catalog images — 2026-11-24

Catalog image areas are 96px tall, with a 160px minimum card width so more products fit in the existing split editor. Cost and stock wrap within smaller cards. The incumbent themes, product photos, controls, mobile stacking and receiving behavior remain intact. `npm run check` and the disposable-database receiving UI browser suite passed, including 320–1440px layouts, both themes, contrast, touch targets and Review. Desktop/mobile captures and a product-photo render were inspected under `output/playwright/stock-receiving/`. The layout detector reported no findings. Live-site deployment is not verified.

The existing TestSprite receiving flow passed all 16 steps against the disposable local Store: [run d81862f2](https://www.testsprite.com/dashboard-v3/o/5ab7f0fd-df67-5a25-8d50-cf950137b75b/projects/abe16d0b-21f0-432e-8a86-72b1436c42fe/execution/dc267ff5-bace-459f-995f-6d7d1af993b5/test/d81862f2-faf3-4eb4-83fd-a6853eae6f06). No stock was saved by that flow.

## Recovery notice placement — 2026-11-24

Stock Receiving and Product catalog now provide a title-row recovery slot. Private draft offers appear there with compact Unfinished receiving / Unfinished product labels and the existing Resume / Discard controls. Other pages retain their existing placement. Desktop keeps the notice to the right; narrow screens wrap it below the title. The existing themes and 44px controls remain unchanged. Rendered checks at 1440, 1280, 390 and 320px found no overflow and confirmed Resume restores both receiving quantities and Add Product names. Captures are under ignored `output/recovery-*.png`.

Focused Product draft and receiving notice tests, `npm run check`, and the rebuilt stylesheet check passed. The broader private-recovery suite did not complete: its offline submission scenario first advanced before asynchronous Review completed; a diagnostic wait then exposed an undefined `.html` value in that suite's response parser. Those diagnostic test edits were removed; the production recovery and submission logic was not changed.

The receiving selection and Review flow passed TestSprite (14/14 steps): [run 70a75ca9](https://www.testsprite.com/dashboard-v3/o/5ab7f0fd-df67-5a25-8d50-cf950137b75b/projects/abe16d0b-21f0-432e-8a86-72b1436c42fe/execution/c292e8ce-5d56-4e39-8ba5-d09fdc696c3d/test/70a75ca9-1a24-4f6a-9a02-6749fe300f5a). Live-site deployment remains unverified.

## Tablet layout parity — 2026-11-25

Tablet widths now retain the desktop catalog/editor split and side-by-side Review/summary. At 768–1180px, compact panel padding, wrapping headings, full-width search and paired quantity/lot/expiry fields keep the existing workflow usable. Phone stacking remains below 768px. Existing colors, typography, controls and transaction behavior are preserved; no tokens or dependencies were added.

`stock_receiving_landscape_browser_test.js` passed 12 viewport rows from 390–1366px, including portrait/landscape tablets and both sides of the 900px shell breakpoint. Geometry checks cover panel alignment, search width, paired lot/expiry fields, retained values, reachable Review/Save and page overflow; editor captures cover both themes. Inspected renders are under ignored `output/playwright/stock-receiving-landscape/`. `inline_receiving_browser_test.js` and `npm run check` passed; the view audit retains an unrelated duplicate `open-register` ID warning in `cashier/shifts.php`. Physical tablets, Safari and touch gestures remain unverified.

The receiving selection/Review flow also passed [TestSprite run 4b187193](https://www.testsprite.com/dashboard-v3/o/5ab7f0fd-df67-5a25-8d50-cf950137b75b/projects/abe16d0b-21f0-432e-8a86-72b1436c42fe/execution/1728f194-a169-4af2-9bdb-eccf9cf78fce/test/4b187193-3602-4e0b-be31-8cf38b426d1b), 15/15 steps against a disposable Store. That run verifies the workflow at its default browser size; tablet geometry evidence comes from Playwright.

### Catalog Add focus — 2026-11-25

Catalog Add to delivery now focuses the added product's disclosure heading instead of its quantity input. The product still opens, but adding it does not programmatically invoke the software keyboard. Barcode scanning keeps its existing quantity focus. The regression reproduces the original input-focus failure and passes with a synthesized Chromium touchscreen tap at 820px, followed by the 12-size responsive checks. `npm run check` and PHP lint passed. Physical software-keyboard behavior remains unverified.

The receiving selection/Review workflow passed [TestSprite run 3372944b](https://www.testsprite.com/dashboard-v3/o/5ab7f0fd-df67-5a25-8d50-cf950137b75b/projects/abe16d0b-21f0-432e-8a86-72b1436c42fe/execution/82561b6e-acbe-4ce3-841c-772e4c66eff4/test/3372944b-b9b3-4640-bc72-007e654bbe90), 14/14 steps. The focused catalog-tap assertion is covered by local Playwright.

## Catalog and delivery spacing — 2026-12-09

The phone catalog scrolls within a bounded, keyboard-focusable region so Delivery lines stay close. Category filters take less vertical space, product names wrap, and cards use one stock status beside the price. The desktop editor aligns quantity and batch fields, keeps the delivery panels at a consistent gap, and gives batch details more space in Review. The draft Review action fills its row.

Local Chromium checks passed for the receiving UI, inline receiving, and 12 phone, tablet, and desktop viewport sizes. Inspected light and dark captures are under `output/playwright/stock-receiving/`. `npm run check` stopped at the existing release-cleanup smoke assertions. Live deployment was not part of this pass.
