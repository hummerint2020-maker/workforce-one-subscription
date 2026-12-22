# Phase 7: company provisioning and the agent (design)

Architect: read-only subagent (opus), Dec 22 2026. Source: PLAN.md «المرحلة 7» and the HQ plan, section «إنشاء الشركات (provisioning)».
Everything here is off by default: with the switch `wfohq_provisioning_enabled` off, the endpoints answer 503, the panels print nothing and no cron runs.

## 0. Found while reading

1. `tools/lockdown/check_site.py` matched `App:` anywhere in the logins file, whose line 1 is the company name (from HQ through the agent). Fixed: each field is read from the start of its own line, and `new_company.sh` refuses control characters in the name (and names over 100 characters).
2. `wp user reset-password` only sends a "password changed" notice. The invite runs a fixed snippet that calls `retrieve_password()` (a link to set a password). Check on staging.
3. `Audit` redacts detail keys matching key/token/secret/password/signature: use `agent_id` and `prefix` in audit details.
4. `check_boundaries.py` B6 sees only literal route strings: register the agent routes with literal strings.
5. HQ accepts names up to 190 characters, the agent 100: HQ refuses to queue a job the agent would refuse.
6. `new_company.sh` exits 0 even when the certificate or a check failed: it gets `--progress-file`.

## 1. Data model (migrations 0016, 0017; `Migrations::LATEST = 17`)

**agent_tokens**: id, name, token_hash CHAR(64) unique, token_prefix CHAR(8), server_code, allowed_ip (optional), base_domain (optional), created_at/by, last_used_at, last_ip, last_agent_version, revoked_at/by, revoke_reason. Token `wfoa_` + 43 base64url characters (32 random bytes); only the sha256 and the prefix are kept. Rotate = create a new one, then revoke the old one.

**provisioning_jobs**: id, company_id, type (`create` | `resend_invite`), status, open_slot (unique; `create:<company>` or `invite:<company>` while the job is open, NULL after), server_code, payload (JSON), agent_id, claim_token_hash, claim_request_id, trace_id, claimed_at, claim_expires_at, started_at, stage, licence_prefix, licence_delivered_at, licence_revoked_at, attempts, result_code, failed_step, site_url, result_hash, result_at, finished_at, review_reason, reviewed_at/by, retry_of, queued_by, created_at, updated_at.

**States**: queued → claimed → running → succeeded | failed | needs_review; queued/claimed (not started) → cancelled; claimed and expired before starting → queued again (key revoked, attempts + 1; after 5, needs_review `claim_retries`); running and expired → needs_review `claim_expired` (a late result or renew of the same claim is still accepted until Ahmed reviews it). From needs_review Ahmed can: Mark site OK (succeeded), Cleaned up — retry (failed, reviewed, plus a new job with `retry_of`), Close (cancelled).

| Result | Job | Company |
|---|---|---|
| ok | succeeded | live, with site_url |
| invalid_payload | failed | failed |
| site_exists, script_failed, checks_failed, interrupted | needs_review | failed |
| invite ok | succeeded | invite sent |
| invite user_not_found, site_not_found, mail_failed | failed | unchanged |

Company moves come from new `CompanyService` methods (lock the company, check the source state, audit with `by=provisioning`): `provisioningClaimed` (pending → provisioning), `provisioningSucceeded` (→ live), `provisioningFailed` (→ failed), `provisioningRetry` (failed → pending), `markInviteSent`. If Ahmed changed the company by hand meanwhile, the claim is refused and the job cancelled; a result then leaves the company alone and flags the job.

**Licence key**: issued (or replaced) at claim inside the claim's transaction (`LicenceService::issueForProvisioning`); revoked when a not-started claim expires or is cancelled (`LicenceService::revokeDelivered`, only if the prefix still matches). A job under review keeps its key.

## 2. Endpoints (`wfo-hq/v1`, listed in `public_routes`)

Guards in order: migrations current and the switch on (else 503 `provisioning_off`), HTTPS (unless `WFOHQ_AGENT_ALLOW_HTTP`), body ≤ 4 KB JSON, `Bearer wfoa_…` by hash (unknown, revoked or wrong IP: the same 401), failures per IP (20 an hour, then 429), 300 requests an hour per token. Responses: `Cache-Control: no-store`, `"api":1`, errors `{code, message}`.

- `GET /agent/jobs?types=create,resend_invite`: sweeps expired claims, returns at most one job (id, type, queued_at), no payload.
- `POST /agent/jobs/{id}/claim` `{request_id}`: locks company, job, licence; returns claim_token (once), trace_id, claim_expires_at, renew_every 300, payload {slug, name, admin_email, plan_code}, licence {key, prefix} for `create`. A replay with the same token and request_id before the start gets a new key and claim token with the same trace_id. Errors 404 job_not_found, 409 job_taken / job_not_queued / company_changed.
- `POST /agent/jobs/{id}/renew` `{claim_token, trace_id, stage}`: +30 minutes; the first `running` sets started_at (never re-queued after that). Lost claims get 409 claim_lost.
- `POST /agent/jobs/{id}/result` `{claim_token, trace_id, result_code, failed_step, site_url}`: validated (codes per type, step `^[a-z_]{0,32}$`, site URL https under `<slug>.`). The same result again: 200 repeat, no writes; a different one: 409 result_conflict.

## 3. HQ screens

Provisioning menu: Agents (create shows the token once with the config line; revoke), Jobs, Review (needs_review and failed jobs, jobs waiting over 15 minutes, agents silent over 10 minutes), Settings (switch off; claim 30 minutes; renew 300 s; 5 attempts; auto-invite off). Panel on the company page: job history and buttons Create site, Cancel, Cleaned up — retry (with a tick that the cleanup script printed Cleaned), Mark site OK, Send/Resend invite. The add-company form gets a "Create the site now" box through two new Companies actions.

## 4. The agent (company repo, `tools/agent/`)

PHP CLI, namespace `WfoAgent`: Config (INI `/etc/wfo-agent.conf`, root 0600), Lock (flock), Log (trace_id per line, never a key or token), Http (curl, HTTPS only, certificate checks, no redirects, 64 KB cap), HqClient, Validator, StateStore (atomic 0600 JSON `jobs/<id>.json`, key in `<id>.key` until the script ends), Resources, Runner (proc_open with an argument array, process group, timeout), Limits (5 an hour, 20 a day, 20 invites an hour), CreateHandler, InviteHandler.

Steps: claimed → validated → resources_checked → starting → creating → script_done → checking → result_pending → acknowledged (end states closed_by_hq, conflict). Each cycle finishes local work first, then claims at most one job.

Recovery: claim answer lost → replay or let it expire (key revoked); before creating → renew, continue on 200, drop on 409; creating → wait for a live child, judge by `done=1`, else `interrupted` (never run the script twice); script_done/checking → run the read-only checks again; result_pending → resend the same body every cycle.

`new_company.sh --progress-file`: `step=<id>` lines and a final `done=1` only on success; failures map to script_failed or checks_failed.

Tests without a server: unit tests (Validator, StateStore, Limits, mapping, Config), a fake HTTPS HQ, a fake new_company.sh that counts runs per slug, SIGKILL at each recovery point, asserting at most one run per slug.

## 5. 7.3 invite

`ProvisioningService::autoInviteIfDue` (switch and auto-invite on): company live, first check done, invite not sent, no invite job ever. Called from `wfohq_licence_checked` and from a create `ok`. The job carries the slug only; the agent runs `wp eval-file tools/agent/invite.php` as the site user, which calls `retrieve_password()` for the company admin. `ok` → `markInviteSent` (never lowers confirmed), then Billing's `tryActivate`.

## 6. 7.4

`tools/remove_failed_company.sh --slug X --base Y [--yes]`: dry run by default; refuses a company whose agent state says ok, a site with employees or extra users, an old logins file (unless `--older-ok`); with `--yes` asks to type the slug, dumps the database to `/root/wfo-backups/removed/`, deletes the site and database with clpctl, removes the crontab, moves the logins and state files to `removed/`, and prints "Cleaned". Agent install guide with copy-paste steps.

## 7. PRs

1. 7.1 HQ: migrations, Provisioning module, endpoints, screens, switch.
2. 7.2 company repo: check_site.py fix, agent create path, `--progress-file`, tests.
3. 7.3 HQ + agent: invites.
4. 7.4 company repo: cleanup script and guide.

## 8. Risks

The agent runs as root; clpctl and WP-CLI behaviour must be checked on staging; a broken-into HQ can still queue up to the local limit; invites need SMTP on company sites; curl may be missing from php-cli.

## 9. Open questions for Ahmed (defaults in use)

1. Claim 30 minutes, renewed every 5, at most 5 automatic re-queues.
2. Local limits: 5 sites an hour, 20 a day, 20 invites an hour.
3. Invite email through `retrieve_password` with our wording, English first.
4. SMTP provider for company sites; until it works, auto-invite stays off and the confirm button stays.
5. Invite sent while the site still shows "Being prepared".
6. "Create the site now" ticked by default when the switch is on.
7. Agent token limited to the server's IP (optional field).
8. Invite `accepted` from the admin's first sign-in: later phase.
9. `checks_failed` (a failed certificate too) goes to review; Ahmed presses Mark site OK.
10. Cleanup keeps the database dump and logins file 30 days.
11. Agent installed by `git clone` of a tagged release.
12. Company names: at most 100 characters, no control characters.
13. Agent silent over 15 minutes with jobs waiting: shown in Review and the daily summary.
