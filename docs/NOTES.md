# Notes


Recent Bugs sa in app notifaction ang zero stock dapat out of stock dili low stock
ang bug naa sa 

#C:\xampp\htdocs\retailmind\src\backend\app\Services\NotificationService.php
#line #47

//$out = (int)$product['quantity_on_hand'] <= 0;
// para ma reproduce 


Quick navigation reference for roles, frontend views, modals, backing client scripts, and backend services.

## Common screen changes

Use `Ctrl+Shift+F` with **Use Exclude Settings and Ignore Files** enabled. Search the screen text, such as `Low stock`, or search the entry number with its `#`. If several files match, use the exact text below or narrow **Files to include** to the linked file. Open this reference directly with `Ctrl+P` → `NOTES.md`. To search all docs, clear **Files to include** and turn off **Use Exclude Settings and Ignore Files**.

Use these entries for a label, empty-state message, badge, filter, or small interaction. Keep entry numbers stable as new rows are added.

In Codex on your phone, open the RetailMind workspace with this file and use this prompt.

> Basaha ang `docs/NOTES.md`. Sa Notifications, ang 0 stock nagpakita og Low stock. Tubaga ra ko sa numero sa pinakaduol nga entry. Kung walay match, tubaga og `Walay entry`.

| No. | Screen or requested change | Exact search text | Where to look | Check in the app |
| --- | --- | --- | --- | --- |
| #01 | Notifications shows **Low stock** for zero stock | `notification-category rounded-md` | [notifications.php](../src/frontend/components/notification/notifications.php) renders the badge using the category label. Search `Out of stock:` in [NotificationService.php](../src/backend/app/Services/NotificationService.php) for how the stock alert title is generated. | Check **Out of stock** for 0 units as Administrator and **Low stock** for a positive quantity at or below the reorder level as Cashier. After marking all stockouts as read, check that they still appear first in **All** and that **Out of stock** remains selectable. Check that **Unread** excludes them. |
| #02 | Replenishment Queue shows an unexpected **Low stock** or **Out of stock** status | `$stock <= 0 ? 'Out of stock'` | [ReplenishmentQueueService.php](../src/backend/app/Forecasting/ReplenishmentQueueService.php) assigns the status. Search `queue-priority` in [replenishment_queue.php](../src/frontend/components/inventory_management/replenishment_queue.php) for the row label and `queue-stock` for the filter. | Check the status badge and filter at 0 units, at the reorder level, and above the reorder level. |
| #03 | Change the Notifications **Show More** link text | `Show More` | [notifications.php](../src/frontend/components/notification/notifications.php), inside `notification-more`. | With more than 10 results, click the renamed link and check that more results appear with the same filter. |
| #04 | Change the Notifications heading for an empty category | `No notifications in this category` | [notifications.php](../src/frontend/components/notification/notifications.php), where it picks the empty heading. | Open an empty category, then check **No notifications** on an entirely empty list without a category. |
| #05 | Adjust the Notifications swipe-to-dismiss distance | `distance < 72` | [notification-dismissal.js](../src/frontend/assets/js/notification-dismissal.js), inside `pointerup`. | On a touch viewport in **All**, try a short and a long left swipe on a read notification with a **Dismiss** button. Check that the long swipe dismisses it and **Undo** restores it. |
| #06 | Change the **Search products** text in Stock Overview | `id="overview-product-search"` | [inventory_overview.php](../src/frontend/components/inventory_management/inventory_overview.php), in the product table search. | Open the product table, check the updated text, and type a product name to verify filtering. |
| #07 | Change the POS **Barcode, product name, or SKU** hint | `Barcode, product name, or SKU` | [pos.php](../src/frontend/components/cashier/pos.php), on the `sku-input` field. | Open POS with an unlocked register, check the new hint, and search for a demo product. |

For **Stock Overview**, the sidebar opens [`src/frontend/components/inventory_management/inventory_overview.php`](../src/frontend/components/inventory_management/inventory_overview.php). Use that path if a search also returns `src/backend/legacy/routes/manager/inventory_overview.php`.

Practice on local demo data. Give each member one text change and one small behavior change. Start with two minutes to find the code and three minutes to edit and verify. Have each member explain what they searched and how they checked the result.

---

## 1. Role Routing & Entry Points

Defined in [`RoleWorkspaceRouter.php`](../src/backend/app/Authorization/RoleWorkspaceRouter.php) and [`sidebar.php`](../src/frontend/components/sidebar.php).

| Role | Landing View | Command Product Target | Key Sections |
|---|---|---|---|
| `super_admin` | `components/super_administrator/dashboard.php` | `components/inventory_management/inventory_overview.php` | Platform Governance, Forecasting, Security Audit |
| `admin` | `components/administrator/dashboard.php` | `components/inventory_management/products.php` | Store Operations, Registers, Calendar, Forecasting, Reports |
| `inventory_manager` | `components/inventory_management/inventory_overview.php` | `components/inventory_management/products.php` | Stock Overview, Products, Replenishment, Receiving, Counts |
| `cashier` | `components/cashier/pos.php` | `components/cashier/pos.php` | Sales (POS, GCash, Shifts, Refunds, Dashboard), Documents |

---

## 2. Workspace View Catalog

### Cashier (`cashier`)
- **Point of Sale**: `components/cashier/pos.php`
  - Partials & Modals: `src/backend/app/Views/sale_receipt_dialog.php`, `cash_drawer_counter.php`, `table_pagination.php`
  - Backing JS: `cart-workspace.js`, `checkout-attempt.js`, `checkout-quote.js`, `cash-drawer-counter.js`, `sale-receipt.js`, `sale-receipt-dialog.js`, `page-navigation.js`
  - Backend Services: `SalesWorkflowService`, `CashierShiftService`, `HeldSaleService`
- **GCash Portal**: `components/cashier/gcash.php` (API: `gcash_api.php`, Receipt: `gcash_receipt.php`)
  - Hold for checking carries checked movements into the hold record. Optional customer name and recipient/sender GCash number are shown with the holding reason in Resolve; resolution notes are optional. Returns retain evidence and approval. New sessions require the Store GCash number, retained in Recent GCash Sessions and handover. Service funds recording is direct, including Product Drawer Transfer; historical approvals remain readable. See `docs/discussions/gcash-held-exchange-clarification.md` and ADR-0035.
  - Verification: `gcash_held_exchange_browser_test.js`, `gcash_session_history_browser_test.js`, `gcash_fund_movements_integration_browser_test.js` (includes the disposable-database upgrade check), `gcash_funding_receipt_contract.php`, `emergency_gcash_handover_contract.php`.
  - Normal handover lists and automatically transfers all outgoing-owned held follow-ups, including inherited items. Original movements and shortage responsibility stay intact; completion posts remaining money movements into current custody. Receiving Cashiers can open the completed inherited receipt. Emergency/service-stop acceptance is unchanged. Verification: `gcash_handover_browser_test.js`, `gcash_follow_up_responsibility_contract.php`; see `docs/discussions/gcash-held-exchange-handover.md`.
  - **Service Fund Movements** tab: own recorded movements across sessions (`gcash_api.php?action=fund_movements`); Administrator GCash Overview uses the same label for all recorders, with All money history available for exchanges/corrections.
  - Verification: `gcash_funding_receipt_contract.php`, `gcash_money_history_contract.php`, `gcash_fund_movements_browser_test.js`, `gcash_fund_movements_integration_browser_test.js`.
  - Partials: `src/backend/app/Views/gcash_receipt_dialog.php`, `gcash_receipt.php`
  - Backing JS: `gcash.js`, `gcash-reference.js`
  - Backend Services: `App\Services\GCashTransactionService`
- **Shift Management**: `components/cashier/shifts.php`
  - Backend Services: `App\Services\CashierShiftService`, `ShiftReconciliationCalculator`, `CashDenominationCounter`
  - Expected drawer cash and current movements are visible before counting; manual movements require source/destination and use a Shift-bound submission token. Earlier records: My History → Drawer Movements.
  - The default page shows the shift summary and an Open shift workspace link. The separate `shifts.php?tab=…` workspace puts tabs below its header with Back to Cashier Shifts navigation: Record movement, Current movements, Close shift, Recent shifts. Tabs preserve drafts, support keyboard navigation and URL selection, and retain native links without JavaScript. Back to Cashier Shifts carries the selected tab in `return_tab`, so reopening the workspace restores it even after a summary reload. Successful movement recording opens Current movements; submitted counts open Close shift; completed closure opens Recent shifts. Inactive panels do not contribute scroll height. Recent shifts always shows numbered pagination and a rows selector (default 15) when records exist.
  - Header money flow: Starting cash + Money in (cash sales/additions) − Money out (cash removals/refunds) = Expected drawer. Sales, Refunds and Drawer movements counts are separate; sales/refunds include all payment methods, while the money flow includes only drawer cash.
  - Verification: `drawer_movement_contract.php`, `drawer_movement_browser_test.js`, `shifts_layout_browser_test.js`; disposable-database HTTP checks: `RUN_CHECKOUT_DB_TESTS=1 php src/backend/tests/cashier_operation_serialization_integration.php --drawer-only`.
- **Cash Refunds**: `components/cashier/refunds.php`. Use **Closing notes** in Cashier Shift to explain a drawer difference.
  - Partials: `src/backend/app/Views/refund_receipt.php`
  - Backend Services: `App\Services\CashRefundService`, `RefundCorrectionReviewService`, `SaleReversalService`
- **Dashboard & History**: `components/cashier/dashboard.php`, `history.php`, `findProduct.php`
  - Backing JS: `cashier-overview.js`
  - Backend Services: `App\Services\CashierOperationalHistoryService`, `ProductCodeLookupService`
  - Transaction History remains scoped to the authenticated Cashier. Cash Refunds and Drawer Movements combine date filters with Category; pagination preserves both. Refund category reflects the original sale's current cumulative refunds across issuers and dates.
  - Receipt History (`components/invoice/sales.php`) is a separate store-wide lookup/reprint workspace for authorized staff, including Cashiers. Viewing another Cashier's receipt does not bypass Supervisor override for refunds. See `docs/specs/cashier-history-consolidation.md`.
  - Receipt History Other Details loads Cash Refund return conditions through `sales.php?action=refund_conditions`. Inventory Managers correct Store returns using `RefundReturnConditionService`; Administrators see read-only history. Cashier requests retain issuing ownership, including dual-role accounts. Verified by `refund_return_condition_manager_browser_test.js` and the disposable Cash Refund persisted/HTTP fixture.
- **Stock Issue Reporting**: `components/cashier/stock_issues.php`
  - Historical clarification messages shared with Inventory Manager: `backend/app/Views/stock_issue_conversation.php`, `backend/includes/stock_issue_conversation_actions.php`, `assets/css/stock-issue-conversation.css`, `assets/js/stock-issue-conversation.js`. Submitted details are locked; legacy messages are read-only and legacy waiting reports join Manager Pending review. The shared entry form is `backend/app/Views/stock_issue_form.php` with `assets/js/stock-issue-form.js`. See `docs/specs/simplified-stock-issues.md`; checks: `stock_issue_correction_contract.php`, `stock_issue_batch_deduction_test.php`, `stock_issue_review_layout_browser_test.js`.
  - Backend Services: `App\Services\StockIssueService`

### Inventory Manager (`inventory_manager`)
- **Stock Overview**: `components/inventory_management/inventory_overview.php`
  - **Stock Movement** tab (`?tab=movement`, legacy `?tab=risk` supported): three consecutive 30-day periods ending yesterday in Philippine time, plus 13 weekly buckets from the same daily sales query. Three page charts summarise weekly movement, fastest movers and history coverage; the table shows current stock, one 90-day sales total, distinct selling days, Fast/Slow/Dead Stock or history limitations, and a separate trend. Criteria use the shared tooltips; details open in a keyboard-accessible right drawer with a 13-week sales chart and stock flow. Default to positive current stock and fewest selling days. Generate Report prints/saves every matching page with the detailed three-period summary and product details. Expiry remains in Overview. Backend: `App\Inventory\StockMovementReader`; view: `stock_risk.php`; assets: `stock-risk.css`, `stock-risk.js`, `info-tooltip.js`. Legacy asset names and links remain supported; manual Physical Counts are preserved. Verification: `stock_movement_reader_test.php`, `inventory_overview_clarity_browser_test.js`. See `docs/specs/inventory-stock-movement.md`.
  - Recent Stock Movements appear below the summary by default: latest 10 additions/receiving and corrections, excluding sales and returns; sortable column headers and five rows per page.
  - Verification: `inventory_recent_movements_test.php`, `inventory_overview_clarity_browser_test.js`
  - Modals: `components/modals/product_overview/` (`expiredStock.php`, `expringSoon.php`, `lowOfStack.php`, `outOfStack.php`, `viewBatches.php`)
  - Backing JS: `inventory-drafts.js`
  - Backend Services: `App\Services\InventoryService`, `BatchInventoryLedger`
- **Products**: `components/inventory_management/products.php` (CSV import: `csv_import.php`, Barcodes: `print_barcodes.php`)
  - Modals: `components/modals/product_overview/product.php`
  - Backing JS: `inventory-drafts.js`
  - Backend Services: `App\Services\ProductService`
- **Replenishment Queue**: `components/inventory_management/replenishment_queue.php`
  - Backing JS: `replenishment.js`, `replenishment-pdf.js`, `report-print-preview.js` (Print / Save as PDF)
  - Backend Services: `App\Forecasting\ReplenishmentQueueService`
- **Stock Receiving & History**: `components/report/stock_receiving.php`, `receiving_history.php`
  - Backend Services: `App\Services\ReceivingService`
  - Receiving keeps the catalog and inline quantities together, stacked on narrow screens, followed by Review. Lot and optional expiry stay visible; absent expiry is Not recorded. Review refreshes relevant conversions and inherited costs; the transaction checks the reviewed conversion again. Account-scoped encrypted recovery and operation tokens preserve drafts and prevent duplicate saves.
  - Each product group supports independent batches through Add another batch. Review requires an explicit current product cost when known batch costs differ. Allocations, cost provenance and choices survive recovery/history; replacement counts use the delivery group, with individual IDs for historical ungrouped receipts. See `docs/verification/independent-receiving-batches-480.md`.
  - Receiving code lookup prefers explicit packaging barcodes over overlapping SKUs, rejects conflicting types and distinguishes inactive/error outcomes. Unknown codes retain their classification in encrypted recovery; manual carton selection requires saved-size confirmation or actual base units. Existing conversions still require refreshed Review. See `docs/verification/receiving-code-recovery-481.md`.
  - Verification: `inline_receiving_browser_test.js`, `stock_receiving_ui_browser_test.js`, `stock_receiving_landscape_browser_test.js`, `stock_receiving_scan_browser_test.js`, `known_receiving_cost_mysql_test.php`, `supplier_replacement_receiving_test.php`.
- **Inventory Control**:
  - Counts use New Count / Recent Counts tabs, direct atomic saving, derived batch totals, and server-side history search/sort/pagination. Page styles: `assets/css/inventory-counts.css`. Verification: `inventory_count_reconciliation_test.php`, `inventory_counts_scan_browser_test.js`, `inventory_counts_workflow_browser_test.js`; agreed flow: `docs/discussions/simplified-inventory-counts.md`.
  - Physical Counts: `components/inventory_management/inventory_counts.php` (`App\Services\InventoryCountService`)
  - Stock Issues: `components/inventory_management/stock_issues.php` (`StockIssueService`): direct record-and-deduct, Pending review with editable verified quantity, and Recent decisions.
  - Supplier Pullouts: `components/inventory_management/supplier_pullouts.php` (`App\Services\SupplierPulloutService`)
- **Investigation & Predictions**: `components/inventory_management/product_investigation.php`, `components/report/predictions.php`
  - Backing JS: `forecast-notices.js`
  - Backend Services: `App\Forecasting\DemandForecastService`

### Administrator (`admin`)
- **Dashboard**: `components/administrator/dashboard.php`
  - Backend Services: `App\Dashboard\StoreOperationsDashboardWorkspace`, `App\Services\DashboardService`
  - Open cashier shifts: uncached `components/auth/shift_status.php`, `open-cashier-shifts.js`, and `app/Views/open_cashier_shifts.php`; refreshes every 30 seconds independently of sales periods.
- **GCash Admin Overview**: `components/administrator/gcash_overview.php` (API: `gcash_overview_api.php`, fragments: `gcash_overview_fragments.php`)
  - Backing JS: `gcash-admin-overview.js`
  - Main tabs: Overview, Transactions, Sessions, Fund movements. Transactions opens the global Unresolved exchanges drawer; Sessions opens Closing checks. Legacy review tab URLs remain supported. Report/session custom dates and secondary record details use drawers. Scope and verification: `docs/discussions/gcash-compact-navigation.md`, `gcash_admin_tabs_browser_test.js`, `gcash_session_history_browser_test.js`, `gcash_fund_movements_integration_browser_test.js`.
  - Backend Services: `App\Services\GCashTransactionService`, `App\GCash\AdminOverviewReport`
- **Store Management**:
  - Register Counters: `components/administrator/registers.php` (`App\Services\RegisterService`)
  - Store Calendar: `components/administrator/store_calendar.php` (`App\Store\StoreCalendar`, JS: `store-staff-availability.js`)
  - Store Configuration: `components/administrator/store_settings.php` (`App\Store\StoreSetupConfirmations`)
  - Operational notifications: `store_settings.php?section=notifications`; `App\Services\OperationalNotificationPolicy` reads Store-wide `notify_low_stock` (On), `notify_adjustment` (Off), `notify_inapp` (On), `notify_email` (Off). Historical personal rows remain; ordinary operational delivery uses central policy. Required-action in-app and Super Administrator technical channels keep their own rules. Retired personal Preferences GET routes redirect; POST returns 410. Verification: `central_notifications_browser_test.js` runs real settings/daily delivery against disposable MySQL with fake mail; `stock_brief_contract.php` preserves nonempty content rules.
  - Shift reminders: `store_settings.php?section=shift-reminders`, directly below Attention thresholds; `App\Services\ShiftReminder` and shell `shift-reminder.js` remind Cashiers through SweetAlert at the configured Philippine time. Later snoozes for ten minutes. Verification: `shift_reminder_test.php`, `shift_reminder_browser_test.js`, `session_activity_http_test.js`; scope: `docs/discussions/store-overview-open-shifts.md`.
  - Fiscal Periods: `components/system_administrator/fiscal_periods.php` (Modal: `components/modals/fiscal_periods.php`, `App\Services\FiscalPeriodGuardService`)
  - Stock Issue Oversight: `components/administrator/stock_issues.php` (read-only)
  - Earlier refund corrections are linked from the matching refund in Receipt History. Assigned Inventory Managers can finish outstanding stock tasks.
- **Forecasting & Approvals**: `components/administrator/model_review.php`, `components/report/forecast_analytics.php`, `components/report/predictions.php`, `forecast_exceptions.php`
  - Backing JS: `forecast-notices.js`
  - Backend Services: `App\Forecasting\StoreModelGovernanceService`, `CandidateEvaluationService`
  - Candidate Analytics: local Administrator and Super Administrator select completed `training_run_id` / `model_version`; persisted fold evaluation and original-date `metadata.held_out_daily` remain separate from final candidate fits, Store observations and independently fitted replay. Missing snapshots remain unavailable. Verification: `candidate_analytics_browser_test.js`, `test_observed_demand.py`, `test_observed_worker.py` (persisted original-date evidence and pinned M5 provenance).
  - Status derivation: `App\Attention\DatabaseAttentionSignalSource` (signals) → `AttentionRuleService` (keys, severity) → `StoreOperationsDashboardWorkspace` (Store status card, dashboard exceptions) → `DemandForecastService::getOperationalIssues` (Predictions page notices)
  - Setup state: `App\Forecasting\ForecastSetupStatus` (`collecting` / `ready` / `active`)
  - Contract Tests: `forecasting_notices_contract.php`, `store_forecasting_operational_workflow_test.php`
- **Reports**: `components/administrator/shift_report.php`, `receiving_history.php`, `sales.php`, `report_generation.php`
  - Operational Audit: `components/system_administrator/audit_logs.php` (Store Reports, CSV and Print / Save as PDF)
  - Shared audit history uses Category (Super Administrator), Module, and Action selectors. Choices respect audit permissions; changing Category narrows Modules, and changing Module narrows Actions.
  - Audit verification: `audit_modules_test.php`, `audit_history_filters_browser_test.js`, `sidebar_rail_labels_browser_test.js`
  - Backend Services: `App\Services\StoreShiftReportService`, `ReportAccessService`, `GrossProfitService`
  - **GCash Transactions** in Generate Report: Administrator-only preview/CSV with date, Cashier, search and exchange-type filters. The GCash Transactions tab sends its applied filters to the same report route for CSV and Print / Save as PDF. Both use `App\GCash\GCashActivityScopeReport` and the same local/tunnel access. Verification: `gcash_report_browser_test.js`, `gcash_admin_tabs_browser_test.js`, `inventory_manager_report_access_contract.php`.
- **Promotions**: `components/inventory_management/promotions.php`

### Super Administrator (`super_admin`)
- **Governance Dashboard**: `components/super_administrator/dashboard.php`
  - Backend Services: `App\Dashboard\DashboardWorkspace`, `PlatformHealthSource`
- **Users & Access**: `components/user_manager/user_manager.php`
  - Modals: `components/user_manager/modals/add_user_modal.php`, `manage_user_modal.php`
  - Backing JS: `profile-picture-crop.js`, `password-feedback.js`, `store-staff-availability.js`
  - Backend Services: `App\Services\UserLifecycleService`, `UserAccountNotifier`, `App\Authorization\DormancyPolicyService`
  - Contract Tests: `src/backend/tests/dormancy_status_tab_contract.php`, `password_policy_contract.php`, `recovery_exclusion_reset_audit_contract.php`, `store_staff_username_notice_contract.php`, `store_staff_email_notice_contract.php`, `smoke_checks.php`
- **Protected Audit Records**: `components/system_administrator/audit_logs.php`
  - Modals: `components/modals/audit_log.php`
  - Backing JS: `audit-log-drawer.js`
  - Backend Services: `App\Audit\ProtectedAuditRecordService`
- **System Health & Attention**: `components/system_administrator/system_health.php`
  - Modals: `components/modals/system_health.php`
  - Backend Services: `App\Services\SystemHealthService`, `App\Attention\AttentionCenter`, `AttentionRuleService`
- **Backup & Restore**: `components/system_administrator/backup_restore.php`, `components/administrator/database_backup.php`
  - Modals: `components/backup/restore_form.php`
  - Shared partials: `components/backup/recovery_key_recommendation.php` (also rendered on both role dashboards)
  - Backing JS: `backup_restore.js`, `backup_recovery_tabs.js`, `backup_status.js`, `backup_review.js`, `backup_key_recommendation.js`
  - Backend Services: `App\Backup\DatabaseBackupService`, `DatabaseRestoreService`, `BackupKeyStore`, `BackupKeyRecommendation`, `RecoveryStore`, `SafetyCopyService`
  - Owners create and download a manual backup each week. Older scheduled backups remain in history.
  - Contract Tests: `backup_workflow_route_contract.php`, `database_backup_workflow_integration.php`, `backup_keyring_test.php`, `backup_key_recommendation_test.php`, `backup_keyring_ui_contract.php`, `restore_compatibility_test.php`
- **Platform Settings & Reset**: `components/system_administrator/system_settings.php`, `components/administrator/reset_data.php`
  - Backend Services: `App\Services\OperationalDataResetService`, `App\Services\TunnelSetupBlockBuilder`
  - Remote Access installer: `src/backend/scripts/tunnel/service_setup.ps1` (ngrok Free / Cloudflare); public connectivity proof: `src/frontend/remote_health.php`
  - Contract Tests: `tunnel_setup_block_contract.php`, `remote_access_setup_test.php`, `remote_access_service_setup_test.ps1`, `remote_access_setup_browser_test.js`, `dormancy_policy_settings_contract.php`
- **Forecasting Pipeline**:
  - Import Sales: `components/system_administrator/forecast_import.php` (`App\Services\ForecastHistoryImportService`)
  - Data Readiness: `components/report/data_readiness.php` (`App\Forecasting\DemandHistoryService`)
  - Model Training: `components/system_administrator/ml_settings.php` (`App\Services\MlJobService`); overview and Jobs / Runs history navigation.
  - Training Configuration: `components/system_administrator/training_configuration.php`; weekly schedule, Candidate Error Limits, and expandable guidance. Open through Configure on Model Training; both Administrator and Super Administrator retain access.
  - Verification: `admin_training_settings_browser_test.js` (settings persistence, authorization, validation, history navigation and JavaScript-free access), `admin_training_request_browser_test.js`, `forecast_landing_browser_test.js`.
  - Analytics & Exceptions: `components/report/forecast_analytics.php`, `forecast_exceptions.php` (`App\Forecasting\ForecastAggregateReader`)
    - Analytics presentation: `src/frontend/assets/css/forecast-analytics.css`; chart grouping: `src/frontend/assets/js/forecast-analytics-chart.js`; shared accessible help: `src/frontend/assets/js/info-tooltip.js`.
    - Analytics verification: `src/backend/tests/candidate_analytics_browser_test.js`, `forecast_analytics_contract.php`, `forecast_analytics_chart_test.js`; shared help regression: `replenishment_tooltips_test.js`, `stock_movement_tooltip_browser_test.js`.

---

## 3. Shared Shell, Auth, Layout & Assets

- **Public Landing & Auth Views**:
  - Landing & Login Modal: `src/frontend/index.php` (CSS: `landing.css`, Hero Asset: `assets/img/retailmind-landing-hero.jpg`)
  - Change Password (Mandatory/Voluntary Dual-Mode): `src/frontend/components/auth/change_password.php` (Contracts: `src/backend/tests/password_change_modes_contract.php`, `password_policy_contract.php`)
  - Profile & Account Info: `src/frontend/components/auth/user_info.php` (CSS: `user-info.css`)
  - Cashier device confirmation: `App\Services\CashierLoginService`, `src/frontend/components/auth/cashier_login.php`, `cashier-login.js`, and shell `session-activity.js`. One active login across assigned Workspaces; old-device approval transfers access, while one-hour inactivity expiry releases it without approval. See `docs/specs/session-policy.md`; checks: `cashier_login_service_test.php`, `cashier_login_mysql_test.php`, `cashier_concurrent_login_http_test.js`, `cashier_concurrent_login_browser_test.js`.
- **Navigation & Layout**:
  - Shell view: `src/frontend/components/sidebar.php` (sidebar navigation, breadcrumbs, session context)
  - Layout JS: `src/frontend/assets/js/sidebar-loader.js` (DOM shell loader), `ui.js` (smart tables `initSmartTables()`, modals, alerts)
  - Common JS: `session-activity.js`, `theme.js`, `info-tooltip.js`, `sw-register.js`
- **Compiled Stylesheet Bundle (`style.css`)**:
  - **Build Script**: `php src/backend/scripts/build_styles.php` (`npm run build:styles`, verify via `npm run check:styles`). Never edit `style.css` directly.
  - **9 Bundle Sources** (`src/frontend/assets/css/`): `global.css`, `forms.css`, `utilities.css`, `sidebar.css`, `dashboard.css`, `tables.css`, `modals.css`, `products.css`, `responsive.css`
- **Standalone Domain CSS Modules**:
  - Landing & Auth: `landing.css`, `user-info.css`, `workspace-guidance.css`, `remote-access-pill.css`
  - Cashier: `cashier.css`, `cashier-pages.css`, `refunds.css`, `refund-corrections.css`, `sale-receipt.css`
  - Inventory: `inventory.css`, `replenishment.css`, `stock-issues.css`, `supplier_pullouts.css`
  - Admin: `admin.css`, `gcash-admin.css`, `registers.css`, `store-settings.css`, `fiscal-periods.css`, `reset-data.css`
  - System: `audit-logs.css`, `backup.css`, `backup_restore.css`, `system-health.css`, `ml-settings.css`
