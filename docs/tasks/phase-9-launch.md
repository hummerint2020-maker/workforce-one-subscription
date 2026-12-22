# Phase 9: ready for the first customer (design)

Architect: read-only subagent (opus), Dec 22 2026. Source: PLAN.md «المرحلة 9». The employee-accounts part (9.4) is
also saved in the company repository as `docs/tasks/employee-accounts.md`.

## 0. Found while reading

1. `wfo_company_admin` has `manage_options`, `create_users`, `edit_users`, `promote_users` and every `ews_*`
   capability (`wfo_lockdown_sync_role()` copies Administrator minus a denied list).
2. **Break escalations skip the company admin and reach the operator.** `break_manager_user_ids()`
   (`includes/trait-breaks.php`) asks for `ews_manager`, `ews_supervisor`, `ews_administrator` and `administrator`;
   on a hosted site `administrator` is Ahmed's operator account. Ahmed receives employee names from every customer
   site and the company admin receives nothing.
3. Employees: `ews_employees.wp_user_id`, email required. `employee_save()` links an existing WordPress user only;
   the plugin never creates users. The seat port wraps the employee insert only.
4. HQ's licence lifetime is the constant `TOKEN_DAYS = 7` (`CheckService`), so an offline expiry cannot be seen on
   staging in under 7 days.

## 1. Items

| Item | Code | Ahmed's step on a real server | Proven in CI | Needs staging |
|---|---|---|---|---|
| 9.1 | HQ `tools/backup/*` + CI round trip | install once, keep the age key offline, monthly restore check | encrypt, restore, verify, tamper test | real offsite upload, restore on the VPS |
| 9.2 | read-only status scripts (both repos) | copy-paste checklist | the pieces (e2e) | the whole path (DNS, TLS, SMTP, agent, push) |
| 9.3 | maybe a staging-only short licence (question 3) | `/etc/hosts` cut and restore | offline modes (already covered) | the real cut mid-shift |
| 9.4 | company plugin, two switches off by default | none | fully (unit + e2e) | real email delivery |
| 9.5 | HQ `docs/runbooks/`, review pack | accountant and legal reviews | restore commands run in CI | — |

## 2. 9.4: employee accounts and break escalation (company repo)

### 2a. Employee accounts (switch `ews_feature_employee_accounts`, off)

- Off: form, handlers and pages exactly as today (golden unchanged); the new action answers "Access denied".
- Data: no table, no schema bump. User meta `ews_invite` {created_by_invite, sent_at, sent_by, sends_today, day,
  accepted_at}; Audit Log rows `employee_invite_sent|failed|accepted`.
- New `src/Employees/AccountRules.php` (pure): modes invite | password | existing | none; codes `login_bad`,
  `login_taken`, `email_exists_unlinked` (needs the "link this user" tick), `email_user_taken`, `email_operator`,
  `password_weak`; `canResend()` → accepted | too_soon (60 s) | daily_cap (5); `inviteStatus()`.
- New port `src/People/Accounts.php` (findByEmail, create, deleteCreated, sendInvite, clearPendingKey), added to
  `PeoplePorts`, implemented in `includes/trait-services.php`.
- `EmployeeService::createWithAccount()`: inside `seats->within('max_employees', 1, …)` create the user, set
  `wp_user_id`, insert; delete the user if the insert fails. The email goes after the lock. Outside enforcement it
  runs under `ews_with_lock('employee_account')` (WordPress has no unique index on email). Archive clears a pending
  key.
- New `includes/trait-employee-accounts.php`: create (`wp_insert_user`, role `ews_employee`), send (the plugin's
  own email with a `get_password_reset_key()` link; a new key kills the old link), resend handler, accepted on
  `after_password_reset` / `wp_login`.
- Permissions: create needs `ews_manage_employees` and `create_users` (company admin yes, EWS Manager no); resend
  needs `edit_user` on the target and `created_by_invite`; nonces `ews31_employee_save`,
  `ews_employee_invite_<employee_id>`. The password is never stored, logged or shown again.
- UI: Add form Account choice (Send invitation [default], Set a password now, Link an existing user, No account
  yet); list Account column (Linked, Invitation sent … expires in …, Expired, Accepted) with Resend.
- Edge cases: same email linked elsewhere → refused; operator → refused and never listed; unlinked existing user →
  explicit tick, password and role untouched; resend replaces the key, 60 s / 5 a day, never after accepted; seat
  full → no user created; limited mode → `subscription`; blocked/setup → the Gate refuses; mail fails → employee
  stays, message to fix email and Resend; archived → link dies.

### 2b. Break escalation to the company admin (switch `ews_feature_break_escalation_company_admin`, off)

- New pure `src/Attendance/BreakRecipients.php`: off → today's roles; on → plus `wfo_company_admin`, and on a
  hosted site (`WFO_LOCKDOWN_VERSION`) Administrators are left out.
- Same channel as today (in-app, Web Push, WhatsApp if on). `new_company.sh --escalate-company-admin` turns it on
  for new companies.

### 2c. Tests

Unit: AccountRules, EmployeeService with fake ports (user created inside the seat callback, rolled back on insert
failure, none on seat_limit, mail after the lock), BreakRecipients, Options. E2E: `e2e_employee_accounts.py` (mail
captured; off unchanged; invite → link → password → /app/; resend kills the old link; expiry; existing email
cases; manager without create_users; bad nonce and forged targets; parallel creates; seat limit and limited mode;
archive) and `e2e_break_escalation.py` (off: operator as today; on: company admin, not the operator; limited still
escalates). Golden unchanged with both off.

### 2d. Mockups

`docs/mockups/employee-accounts/` in the company repo: Add form, existing-email states, list column and Resend,
invitation email, Features switches, refusal messages, the escalation as the company admin sees it.

## 3. 9.1 and 9.5: HQ backup and restore (`tools/backup/`, never shipped)

- `hq_backup.sh` (root, daily cron): `mysqldump --single-transaction --hex-blob --routines`; `hq_snapshot.php`
  writes per company subscription status, standing, period end, invoice balances, payment totals, licence state,
  job states, plus audit count, max id and a hash over (id, action, created_at); a manifest with sha256s and the
  migration version; one tar of dump + signing key file + wp-config.php + snapshot, encrypted with **age** to a
  public recipient (nothing plain on disk); upload with rclone; retention; PASS/FAIL lines.
- `hq_restore.sh --archive X --identity KEY --mode check|production`: `check` restores into a new database and an
  unserved folder with cron, outgoing HTTP and mail blocked, runs `hq_verify.php`, then drops it all. `production`
  is the disaster runbook and asks for "RESTORE".
- `hq_verify.php`: the snapshot recomputed equals the saved one; migrations current; payments unique; paid ⇒
  paid_at; the restored key's public key matches the active `signing_keys` row; sign-then-verify passes.
- CI: back up the CI site with a temporary age key, restore to a second database, verify; change one payment and
  expect FAIL; grep the archive and logs for the secret key, DB password and salts.
- Never in plain text: the signing secret (the spare offline key is never on the server), wp-config.php, the age
  private key (never on the server), email bodies and personal data, SMTP/API secrets. CloudPanel's own remote
  backup may copy the key file unencrypted: exclude it or turn it off for HQ.
- 9.5: `docs/runbooks/hq-backup-restore.md` (Arabic, copy-paste) and `docs/launch/review-pack.md` (questions for
  the accountant: VAT, numbering, e-invoice, payment text; for the lawyer: terms, DPA and privacy notice for face
  photos under PDPL 151/2020, data location, suspension and export policy).

## 4. 9.2 and 9.3: staging

Read-only status scripts (`tools/staging/hq_status.php`, `tools/staging/site_status.php`) whose output Ahmed pastes.
9.2 checklist: create → live; admin invite; employee invite accepted; break past the limit reaches the company admin,
not the operator; renewal moves the period; exports in full and limited mode. 9.3: cut HQ with `/etc/hosts`, make
the licence end soon (question 3), expect limited with attendance working and no rows lost; pay, restore, "Ask HQ
now" → full.

## 5. PRs, in order

1. Company: design and mockups (9.4). 2. Company: escalation switch. 3. Company: employee accounts. 4. HQ: backup,
restore, verify, CI round trip, runbook. 5. HQ: staging short licence (only if question 3 is yes). 6. Both: status
scripts and `--escalate-company-admin`. 7. Ahmed's staging run. 8. HQ: review pack and PLAN.md ticks.

## 6. Risks

No SMTP on company sites; the 24 h link; a lost age key; CloudPanel backups leaking the key; the restore copy
sending mail (the guard is mandatory); a staging-only path leaking into production; creating users widens account
mistakes; operator alerts stop once the switch is on.

## 7. Open questions for Ahmed (defaults in use)

1. Accounts by invitation by default, with "set a password" and "link existing"? [yes]
2. Invitation link lifetime? [WordPress's 24 h]
3. 9.3 on staging: staging-only short licence, or a test over days? [staging-only constant]
4. Employees with no email? [email stays required; daily workers cover the rest]
5. Resend in limited mode? [denied]
6. May an EWS Manager create accounts? [no; company admin only]
7. Operator account stops getting customer escalations on hosted sites? [yes]
8. Escalation channel? [in-app and push as today; email later]
9. New companies get the escalation switch on? [yes]
10. Backup encryption and storage? [age, private key printed and on USB offline; storage such as Backblaze B2]
11. Retention and restore check? [14 daily, 8 weekly, monthly check]
12. Staging on the same VPS or a separate one? [same VPS, its own subdomains]
13. Invitation email language? [the site's language]
