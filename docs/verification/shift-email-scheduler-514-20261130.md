# Installed shift email scheduler verification — #514

Verified on Windows, 2026-11-30, in the dedicated `implement/514` worktree,
based on `8fb60426` (the #511–#513 integration). Ponytail full and TDD applied at
the agreed public installer/CLI seam.

The new acceptance test first failed because the dedicated installer did not
exist. The first live run then caught mixed Windows PowerShell log encodings;
the runner now appends timestamps, native output and exit results as UTF-8.
The final installed test passed.

```powershell
$env:RUN_DB_TESTS='1'
node src/backend/tests/shift_email_scheduler_test.js
node src/backend/tests/shift_email_cli_test.js
```

The real scheduler test installed `RetailMind Synthetic 514 4b819d617948` under
SYSTEM in a temporary installation whose path contained spaces, using a random
disposable MySQL database. The normal installer/runner invoked the real CLI and
evaluator through the existing controlled clock/fake Brevo transport fixture.
No real mail, web server, browser or authenticated Cashier session was used.
The pre-existing `RetailMind Daily Notifications` task was not modified.

Observed:

- The first installed evaluation before the deadline captured no mail. The real
  minute trigger evaluated at the deadline and captured exactly two separate
  messages. Registered triggers were startup plus `PT1M`, with SYSTEM identity
  and `IgnoreNew` overlap policy.
- Reinstalling retained one task and did not resend accepted messages.
- An overlapping scheduled/manual evaluation captured only two messages.
- A worker exited 7 immediately after capturing one message. Restarting retained
  an unknown outcome and sent only the other recipient. Further restarts sent
  no duplicates.
- Disabling the task, advancing the fixture clock within the delivery window
  and reinstalling sent two eligible messages; recovery after expiration sent
  zero and reported two expired recipients.
- Final logs included `accepted:1, unknown:1`, then short-outage
  `accepted:2`, then expired-outage `expired:2`; timestamps at
  `07:34:42`, `07:34:50`, and `07:34:55` Philippine time respectively. Exit
  status logging preserved the synthetic crash's exit 7.
- Cleanup removed the unique task, temporary installation and disposable
  database. A separate missing-PHP startup probe returned exit 1.

The existing CLI acceptance suite also passed timing boundaries, all policy
gates, recipients/privacy, retries, settings changes, restarts and concurrency.
Node syntax, PowerShell parser and diff-whitespace checks passed.

Not exercised here: actual Windows reboot/power loss, real Brevo/inbox delivery,
or a disconnected physical network. Startup registration and controlled outage
recovery were verified without rebooting the user's PC. Standard checks,
session/open-shift regressions and TestSprite are delegated to the parent
integration verification; this report does not claim they passed. The Store PC,
database and internet must be available for live delivery.
