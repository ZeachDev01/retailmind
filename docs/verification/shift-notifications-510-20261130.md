# Store notification and Shift reminder verification — #510

Implemented on `integration/spec-510` in isolated worktrees. The root working
tree and its concurrent user changes were preserved. The changes are proposed
in [PR #515](https://github.com/ZeachDev01/retailmind/pull/515), not deployed to
the live Store installation.

## Behavior and acceptance coverage

- Administrator Store Configuration owns optional Low stock, Inventory
  adjustments, In-app and Email policy. Historical personal choices remain
  stored but no longer govern Store operations. Required/security channels and
  technical transport governance retain their separate rules.
- Late-open shifts are due immediately. Previous-day guidance has one OK action
  leading to Close shift, with session/date acknowledgement and lock, payment
  and dialog deferral. Normal counting, held-sale checks and timestamps remain.
- Shift email defaults Off. The real CLI evaluator was tested against disposable
  MySQL data, a controlled Philippine clock and fake Brevo responses. Coverage
  includes inclusive deadlines, expiration, policy gates, account recipients,
  privacy, shared/missing addresses, partial failure, five-minute retries,
  unknown outcomes, concurrent runs, crashes/restarts and outage recovery.
- Real settings/browser checks cover authorization, CSRF, validation,
  persistence, retired personal routes, queued operational delivery, Stock Brief
  audience, required-action exceptions, desktop/mobile and light/dark themes.
- The dedicated minute/startup Windows task was installed and exercised under
  SYSTEM in a disposable installation; see the
  [scheduler evidence](shift-email-scheduler-514-20261130.md).

Integrated `npm run check`, `npm run check:contracts`, central notification and
Shift reminder browser suites, session-activity HTTP regression and Shift email
CLI acceptance passed. The reminder browser suite includes the live open-shift
overview regression. Brevo sender/settings/template contracts also passed.

## Independent review and fixes

The Standards review found one fixture-isolation issue: the daily fake-mail
fixture could read developer diagnostics. It now supplies temporary backend and
log paths to the real daily entrypoint; developer files are neither read nor
renamed by that fixture.

The Spec review reproduced a retry crossing its original expiration between
claim and dispatch after a schedule change. A regression first captured three
messages instead of two. The final dispatch check now enforces both the original
and current windows. Tests also cover the exact inclusive cutoff and subsequent
evaluation after expiration.

## TestSprite

The scoped acceptance rerun passed **26/26 recorded steps**, verifying central
settings persistence, the disabled/default-Off shift email control, previous-day
OK navigation and no repeated alert after reloading Close shift.
[TestSprite execution](https://www.testsprite.com/dashboard-v3/o/5ab7f0fd-df67-5a25-8d50-cf950137b75b/projects/abe16d0b-21f0-432e-8a86-72b1436c42fe/execution/fcbca669-8528-4e28-927f-2868762caa95/test/35f593a0-7af4-4a7f-b2e8-5a3312977b74).

The initial run completed the requested flow but failed an additional viewport
release check outside the plan. Its failing step and captured HTML were inspected;
the HTML confirmed the Close shift URL, selected tab and cash-counting content.
The service withheld its stored-script bundle. The rerun made the default-viewport
scope explicit; device/theme evidence belongs to the local browser tests.
All TestSprite data was synthetic, real mail was disabled and its disposable
database/server were removed afterward.

## Limits and existing failures

The first GitHub browser-workflow job failed in the existing Receiving suite.
Running `stock_receiving_scan_browser_test.js` on both the PR and its unchanged
`1c38630f` base reproduced the same stale history assertion and Cashier checkout
timeout. The test now logs out temporary role sessions before closing their
browser contexts, checks the current package-conversion display, and opens the
Stock Issue detail form with its actual batch allocations for approval. The full
Receiving workflow then passed locally; application behavior was unchanged.

Additional checks outside the changed behavior encountered existing fixtures:

- `held_sale_shift_contract.php`, `abandoned_shift_held_sales_contract.php` and
  `sale_shift_attribution_contract.php` lack confirmed purchase costs. These
  failures were reproduced on the unchanged integration base.
- `stock_issue_contract.php` has no open Fiscal Period covering 2026-11-30.
- `administrator_welcome_email_contract.php` expects a warning on failed welcome
  mail, while the unchanged `user_manager.php` handler sets a success message.
- View checks retain the existing duplicate `open-register` ID warning. PHP 8.5
  also emits existing SQLite deprecation notices.

No real Brevo/inbox delivery, physical-device check or actual reboot was tested.
Apply the additive `202611300001_shift_email_deliveries` migration and install the
dedicated task when deploying; follow the
[deployment guide](../guides/SHIFT_EMAIL_SCHEDULER.md). Installation preserves
notification choices, and shift email remains Off until explicitly enabled.
The Store PC, database and internet must be available for delivery.
