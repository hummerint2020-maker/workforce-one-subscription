# HQ backup and restore (Phase 9.1)

Server tools; they are not part of the plugin zip. The copy-paste guide for the server is
`docs/runbooks/hq-backup-restore.md` (Arabic).

- `hq_backup.sh`: one age-encrypted archive (database, signing key file, wp-config.php, state snapshot, manifest).
- `hq_restore.sh`: restores an archive into an isolated copy (own database and user, no cron, mail or HTTP) and runs
  `hq_verify.php`, then removes the copy.
- `hq_snapshot.php`: companies, subscriptions, invoices, payments, licences, jobs, signing keys and an audit-trail
  hash in a fixed form; written at backup time and recomputed on the restored copy.
- `hq_verify.php`: the restored copy matches the snapshot, migrations are current, money rules hold, the restored
  signing key matches its registered public key and signs.

CI: `tests/backup_roundtrip.sh` (backup, restore and check; a changed archive and a wrong key fail; no secret in the clear).
