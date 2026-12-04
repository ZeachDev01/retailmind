# Fresh-install deployment checklist

Use this checklist to accept a new Windows Store PC installation. The complete
procedure is in the
[fresh Windows localhost installation guide](guides/WINDOWS_LOCALHOST_INSTALL.md).

For the full manual functionality test by role, hardware, local/LAN/tunnel
access, and recovery, follow the
[Store PC functionality checklist](verification/STORE_PC_FUNCTIONAL_ACCEPTANCE.md).
Record actual results on the deployment PC before final acceptance.

## Before installation

- [ ] Windows is 64-bit and XAMPP provides Apache, MySQL/MariaDB, and PHP 8.2+
  (8.3 recommended).
- [ ] PHP has `fileinfo`, `gd` with JPEG/PNG/WebP support, `pdo_mysql`, `openssl`,
  and `mbstring`.
- [ ] Composer and Git are installed. Node.js, npm, and Python are optional.
- [ ] Any LAN- or tunnel-facing Apache origin serves a clean release directory,
  not a development checkout. Worktrees, captures, exports, and test fixtures
  are kept outside the Apache document root.
- [ ] `.env` was copied from `.env.example`, every placeholder is replaced, and
  the file is not tracked.

## Application and database

- [ ] `composer install` completed. `composer.lock` and `vendor/` are not
  committed; network access is required.
- [ ] The target database was empty before importing
  `src/backend/database/sql/schema.sql`. It is never imported into an operating
  Store; existing databases use `update.sql` after a backup.
- [ ] The import seeded roles and one disabled `superadmin` account. Product and
  transaction tables are empty unless the optional `composer seed:products` command was used.
- [ ] `php src/backend/scripts/migrate.php` reports no pending migration.
- [ ] `php src/backend/scripts/provision_superadmin.php` printed a unique temporary password.
  First sign-in as `superadmin` required a password change, and the new password
  worked after signing out. Keep LAN and tunnel access disabled until this is complete.

## Storage and recovery

- [ ] Apache and the scheduled-task account can write to the storage directories
  under `src/backend/storage/`.
- [ ] `BACKUP_STORAGE_PATH` is absolute, persistent, outside the application and
  web root, and shared by Apache and CLI recovery commands.
- [ ] A manual Database Backup completes and validates.
- [ ] The Recovery Key is downloaded and stored off the Store PC, separate from the
  backup packages.
- [ ] The weekly Scheduled Backup day, time, and destination are reviewed.

## Background jobs

- [ ] `setup_scheduled_tasks.bat` registered `RetailMind ML Scheduler`,
  `RetailMind Daily Notifications`, and `RetailMind Weekly Backup`.
- [ ] Each task has a successful manual run and a new log entry under
  `src/backend/storage/logs/`.
- [ ] Python is either installed for forecasting or explicitly accepted as
  unavailable. Notifications and backups do not depend on Python.

## Web access and remote access

- [ ] Apache denies `.env`, backend paths, logs, SQL files, backup packages, and
  model artifacts.
- [ ] The local URL loads over HTTP, or HTTPS is configured before production use.
- [ ] The Store LAN address is reserved in the router, and a LAN hostname resolves
  on the tablet, or the reserved-IP fallback is recorded as an open gap. See
  [stable local address and trusted HTTPS](guides/LOCAL_ADDRESS_AND_HTTPS.md).
- [ ] Session cookies are `Secure` on HTTPS. For simultaneous HTTP localhost and
  HTTPS LAN/tunnel access, omit `SESSION_SECURE_COOKIE` to use request-based
  detection; force `true` only when all entry points use HTTPS.
- [ ] Cloudflare Tunnel setup uses the generated Store PC block. `cloudflared.exe`
  is downloaded on demand, not present in a fresh clone.
- [ ] Remote sign-in reaches the intended Workspace. `admin`,
  `inventory_manager`, and `cashier` keep their localhost capabilities; the Super
  Administrator stays local-only.

## Repository checks

- [ ] `npm run check` passes.
- [ ] `npm run check:contracts` passes.

## Machine-level acceptance

The following need the actual Store PC and cannot be proven by a documentation
review:

- [ ] Apache and MySQL start after a reboot and after power loss.
- [ ] Scheduled tasks run with no interactive user signed in.
- [ ] The real barcode scanner and thermal printer work.
- [ ] Cloudflare account, token, DNS, Access policy, and HTTPS are correct.
- [ ] The tablet opens the LAN HTTPS address without a certificate warning, and
  the home-screen icon launches that address in standalone mode.
- [ ] A restore on replacement hardware meets the recovery target.
