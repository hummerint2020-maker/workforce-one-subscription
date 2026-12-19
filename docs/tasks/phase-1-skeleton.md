# Phase 1: HQ plugin skeleton (design)

Issue #1. Architecture rules: the "المعمارية" section of PLAN.md. Saved before implementation, as CLAUDE.md asks.

## Scope

1.1 `wfo-hq/wfo-hq.php`, autoloader for `WfoHq\`, capability `wfohq_manage`, empty wp-admin menu.
1.2 Numbered migrations runner.
1.3 PHPUnit, phpstan, phpcs, GitHub Actions CI, `CLAUDE.md`.
1.4 `audit_log` table and `Audit->record()`.

Acceptance: clean activation on WordPress, migrations run exactly once, CI green. No module code (Plans, Companies…) and no customer screen.

## Files

| Path | Purpose |
| --- | --- |
| `wfo-hq/wfo-hq.php` | Header (Requires PHP 8.1, WP 6.5). Old syntax only before the version check: on PHP < 8.1 it shows a notice and returns. Constants, activation hook, `Plugin::boot()`. |
| `wfo-hq/uninstall.php` | Keeps every table, option and the capability (money records are never deleted). |
| `wfo-hq/src/autoload.php` | `spl_autoload_register`: `WfoHq\X\Y` → `src/X/Y.php`. |
| `wfo-hq/src/Plugin.php` | Composition root: lazy `db()`, `clock()`, `transaction()`, `audit()`, `runner()`; hooks `plugins_loaded`, `admin_menu`, `admin_notices`; `activate()`. |
| `Platform/Clock/{Clock,SystemClock,FrozenClock}.php` | UTC `DateTimeImmutable now()`. |
| `Platform/Db/{Connection,Db}.php` | `Db` wraps `$wpdb`: `table()`, `exec()`, `insert()`, `var()`, `row()`; throws `StorageError` when `$wpdb` fails. |
| `Platform/Db/{Transaction,DbTransaction}.php` | `run(callable)`: BEGIN/COMMIT/ROLLBACK; nested calls join the outer one. |
| `Platform/Errors/{DomainError,StorageError}.php` | Rule broken (stable code) / database refused. |
| `Platform/Migrations/MigrationFiles.php` | Pure: lists `NNNN_name.php`, rejects bad names, duplicates and gaps. |
| `Platform/Migrations/{Migrations,Runner}.php` | `LATEST`, option names, `isCurrent()`; the runner (below). |
| `Platform/Security/Capabilities.php` | `MANAGE = 'wfohq_manage'`, `grantOnActivation()`. |
| `Platform/Admin/{Menu,Notices}.php` | Top-level menu for `wfohq_manage` showing the database version; notices for a failed migration, a database newer than the code, nobody holding the capability. |
| `Platform/Audit/{Audit,AuditStore,WpdbAuditStore,RequestContext,WpRequestContext}.php` | The audit service, its storage and who/where. |
| `migrations/0001_create_audit_log.php` | The table below. |
| `composer.json`, `phpunit.xml.dist`, `phpstan.neon.dist`, `phpcs.xml.dist`, `.github/workflows/ci.yml` | Dev tools and CI. |
| `tests/unit/*`, `tests/integration/*`, `tests/check_boundaries.py`, `tests/boundaries.json` | Tests and the boundary check. |
| `CLAUDE.md` | Same working method as the plugin repo, plus the layer rules. |

## Migrations runner

1. `plugins_loaded` (every request type): stored `wfohq_db_version` ≥ `Migrations::LATEST` → return (one autoloaded option read).
2. A stored `wfohq_migration_error` younger than 5 minutes → return (activation ignores the wait).
3. `GET_LOCK('wfohq_migrate_<md5(db+prefix)>', 0)` (10 s on activation). Not granted → return.
4. Read the version again with SQL from the options table (no object cache). Higher than the files → "database newer than code", run nothing.
5. `ignore_user_abort(true)`. For each file above the version, in order: run it, `update_option` the version to N at once, `audit->record('schema.migrated', 'schema', N)`.
6. A migration throws → stop; the version stays at N−1; store `{number, message, failed_at}` in `wfohq_migration_error`; `error_log`; the plugin stays active and the admin sees a notice.
7. All done → delete the error option. `RELEASE_LOCK` in `finally`.

Network-wide activation on multisite is refused. Migrations must be safe to run twice (MySQL DDL commits implicitly), so a retry after a failure simply re-runs N.

## audit_log

```sql
CREATE TABLE IF NOT EXISTS {prefix}wfohq_audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,   -- 0 = system, cron, CLI
  action VARCHAR(64) NOT NULL,
  object_type VARCHAR(32) NOT NULL,
  object_id VARCHAR(64) NOT NULL DEFAULT '',
  details LONGTEXT NULL,                               -- JSON object
  ip VARCHAR(45) NULL,                                 -- NULL for CLI and cron
  `at` DATETIME NOT NULL,                              -- UTC
  PRIMARY KEY (id),
  KEY object (object_type, object_id, id),
  KEY actor (actor_user_id, id),
  KEY at (`at`)
) ENGINE=InnoDB
```

`Audit->record(string $action, string $objectType, int|string $objectId = '', array $details = []): int`

- `action` matches `^[a-z0-9_]+(\.[a-z0-9_]+)+$`, `objectType` `^[a-z_]{1,32}$`, `objectId` at most 64 characters.
- A detail key containing `key`, `token`, `secret`, `password` or `signature` is stored as `[redacted]`, at any depth.
- JSON with `JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE`; over 64 KB it is replaced by `{"_truncated":true}` plus the first keys that fit.
- Actor and IP from `RequestContext` (`REMOTE_ADDR` only, validated); time from `Clock`.
- Runs inside the caller's transaction: a failed audit write cancels the change, a rolled-back change leaves no row. Throws `StorageError` on failure.
- It is an instance method (the plan wrote `Audit::record()`) so services receive it and tests replace it.

Append-only, realistically: the store has `insert()` only, the boundary check forbids UPDATE/DELETE/REPLACE/TRUNCATE on the table, no screen deletes, uninstall keeps it. The database user can still delete rows; root-created triggers on HQ's own server are an optional phase 9 runbook item.

## Capability

Granted on activation to the activating user only, only if they have `manage_options`, and only while nobody holds it (otherwise any administrator could deactivate and reactivate to give it to themselves); never to the administrator role. WP-CLI activation has no user, so nobody gets it, and a notice to administrators prints `wp user add-cap <user> wfohq_manage`.

## CI

- `lint`: `php -l` on 8.1, 8.3, 8.4.
- `static` (8.3): phpstan level 6 with the WordPress extension, phpcs (PHPCompatibility `8.1-` plus the WPCS security sniffs only: PreparedSQL, PreparedSQLPlaceholders, NonceVerification, ValidatedSanitizedInput, EscapeOutput), PHPUnit, `check_boundaries.py`.
- `integration` (PHP 8.1, MySQL 8.0, WP-CLI 2.12, latest WordPress, `WP_DEBUG_LOG`): activate as the owner, run `tests/integration/run.php`, deactivate/reactivate and check nothing ran twice, render the admin page, `debug.log` must be empty, uninstall keeps the table. Uploads `wfo-hq.zip`.

## Tests

- Unit: `MigrationFiles` (order, gap, duplicate, bad name, `LATEST` equals the files), `Audit` (validation, redaction, JSON, truncation, clock and context, id), `DbTransaction` (nesting, rollback, only the outer commits).
- Integration: activation (option, table shape, one `schema.migrated` row per migration), a fixture good `0001` + failing `0002` (version stays 1, error stored; after the fix only `0002` runs), a lock held by another connection stops the runner, audit row in UTC with actor and IP, rollback leaves no row, capability (owner yes, second administrator no), uninstall keeps data.

## Risks

- Migrations are never atomic; safety rests on the run-twice rule and review.
- Migrations on `plugins_loaded` delay the first request after an update: keep them small.
- Any WordPress administrator can edit code: HQ should have one admin account with 2FA.
- PHPUnit 11 needs PHP 8.2, so unit tests run on 8.3; the 8.1 floor is covered by lint, PHPCompatibility and the 8.1 integration job.

## Open questions for Ahmed (defaults used until he answers)

1. Who gets `wfohq_manage`? Default: only the user who activates the plugin.
2. Uninstall: default never deletes data.
3. Minimum PHP 8.1 and WordPress 6.5: which PHP will the HQ server run?
4. Admin language: default English strings in `__()` (text domain `wfo-hq`), Arabic translation later.
5. Will HQ sit behind Cloudflare or another proxy? Default: `REMOTE_ADDR` only.
6. Audit retention: default forever.

## Where the code differs from this design (after review)

- `schema.migrated` entries are written as the system (actor 0, no IP), whichever request triggered the update; `WpRequestContext` also gives no IP for cron.
- `MigrationFiles` skips dotfiles and non-`.php` names (`.DS_Store`, editor backups); a bad `.php` name is stored as a migration error (number 0) instead of failing silently.
- After saving each version the runner reads it back; if it did not stick, that counts as a failure.
- `DbTransaction` compares the database connection id at the start and before `COMMIT`: if WordPress reconnected in the middle, it throws instead of reporting a half-saved change as success.
- `Audit` turns objects in `details` into arrays before redacting, so a secret inside an object is redacted too.
- The lock name uses the database name and table prefix from `$wpdb` (no `DB_NAME` constant).

## Codex review (PR #10), applied

- `DbTransaction` holds one database session: WordPress's automatic reconnect is off from `START TRANSACTION` to the end, so a lost connection ends in an error (or WordPress's database error page) instead of a query rerun on a new session outside the transaction. A failed `COMMIT` throws `CommitUncertain` (the change may or may not be saved: read it back before retrying, by its idempotency key in phase 6). CI kills the session between two writes on MySQL and checks from a new connection that nothing was saved.
- The runner saves each version and its `schema.migrated` entry in one transaction; if the entry cannot be written the version stays behind (object cache cleared) and the next run reapplies the rerunnable migration and writes one entry.
- The runner takes the expected version (`Migrations::LATEST`); a folder that ends anywhere else (empty, or the last file missing) fails with both numbers and runs nothing.
- `tests/__pycache__` removed from git and ignored.
