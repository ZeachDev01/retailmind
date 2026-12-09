# Scheduled weekly backups and managed recovery-key custody

The automatic backup decision below has been retired. Store owners create and download a manual backup each week. Existing scheduled packages and history remain available for recovery. The Recovery Key decisions still apply.

RetailMind originally created one verified encrypted Scheduled Backup every week without an operator, kept only the newest automatic package, wrote it to a configurable Backup Destination outside the web root, and caught up once after missed weeks. The Windows scheduler ran it with an in-app catch-up fallback on the Store PC.

Recovery Key custody becomes a Backup Keyring. Importing another installation's key stays additive by default, promoting an imported key archives rather than deletes the old Primary Recovery Key so old packages remain recoverable, and deleting a key requires a password-confirmed warning. Administrators are prompted to save the specific key that encrypted the newest backup, and acknowledgement is recorded only after a successful download. This deliberately favors recoverability over a minimal single-key model.

Restore accepts packages from known older database structures through registered upgrade adapters while preserving the destination migration ledger. Unknown or newer structures are rejected with the missing migrations named. This keeps the existing portable-schema rule of never replaying a source package's DDL and avoids silently guessing at future structures.

Consequences: the destination accumulates retained automatic packages until the next successful run replaces them; the keyring can hold multiple keys indefinitely; and compatibility depends on maintaining an adapter for each older structure that must remain restorable.

2026-11-24 clarification: Recovery Key prompts open only after an operator successfully downloads a manually created backup, using that package's fingerprint. Scheduled backups do not interrupt dashboard visits or other Administrator accounts. Export acknowledgements and password-protected Keyring actions remain available.
