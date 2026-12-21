# Phase 3: licences and the licence check (design)

Issue #3. Architecture: PLAN.md «المعمارية». Saved before implementation, as CLAUDE.md asks.

## A) Modules

**Licensing** (owns `signing_keys`, `licences`, `checkins`) depends on Companies, Subscriptions, Plans; nothing depends on it. Archiving a company does not touch its licence: the mode is computed at every check, so an archived company gets a signed `blocked`. **Revoking is not blocking**: a revoked key gets no signed answer (the site falls back to `limited` after `exp` in phase 5); to lock a site, suspend or cancel its subscription.

Platform additions (phase 7 reuses them): `Security/{Random, SystemRandom}` (randomness through an interface, since B1/B2 refuse `random_bytes`), `RateLimit/{RateLimiter, WpdbRateLimiter}` owning `rate_hits`.

- Domain: `Base64Url`, `LicenceKey`, `LicenceStatus`, `Mode`, `LicenceState`, `ModePolicy`, `CheckRequest`, `LicencePayload`, `Token`, `Licence`, `Checkin`, `SiteHost`.
- Application: `LicenceRepository`, `SigningKeyRepository`, `Signer` (+ `SigningUnavailable`), `LicensingSettings`, `LicenceService`, `CheckService` (+ `CheckRefused`), `SigningKeyService`, `CheckinsPurgeService`.
- Infrastructure: `LicensingModule`, `WpdbLicenceRepository`, `WpdbSigningKeyRepository`, `FileSigner`, `LicenceCheckController`, `LicencePanel`, `LicensingActions`, `KeyRevealPage`, `SigningKeysPage`, `SigningKeyCommand`, `SettingsReader`.

Audit details never use the words key, token, secret, signature (Audit redacts them): use `prefix`, `old_prefix`, `fingerprint`, `kid`.

## B) Migrations (LATEST = 9)

- `0006_create_signing_keys`: kid (PK, ascii), public_key CHAR(43) unique, created_at, retired_at.
- `0007_create_licences`: plan columns; `key_hash` CHAR(64) unique, `key_prefix` CHAR(8), **one row per company** (unique company_id: rotate replaces hash and prefix in place, the checkins stay attached), KEY last_check_at. `last_mode_applied_at` = when the reported mode last changed.
- `0008_create_checkins`: plan columns, KEY (licence_id, id), KEY at.
- `0009_create_rate_hits`: (bucket, window_start) PK, hits.

## C) Signing

- Key file: one line `wfohq-ed25519-v1 <kid> <base64url(64-byte sodium secret key)>`. The kid inside the file is HQ's current kid. kid `^[a-z0-9]{1,16}$`, default UTC year + next free letter (`2026a`).
- `FileSigner` refuses (`SigningUnavailable`) when the constant is missing, sodium missing, file unreadable or malformed, group/other permission bits set, the file inside ABSPATH, the kid missing or retired in `signing_keys`, or the derived public key differs from the row. Then the endpoint answers 503 and owners see an admin notice naming the reason (never the key).
- CLI: `wp wfo-hq signing-key create --file=<abs> [--kid=]`, `list`, `retire <kid> --reason=`. `create` refuses no sodium, relative path, missing/unwritable parent, a path inside ABSPATH or WP_CONTENT_DIR, an existing file or kid; creates with `fopen(x)` under `umask(0277)`, chmod 0400, registers the public key in a transaction with audit, unlinks the file if that fails; prints the `define` line and the TrustedKeys line for the company plugin. Run it as the PHP-FPM site user.
- Rotation: create new key → release plugin with both kids → point the constant at the new file → retire the old kid after ≥ 7 days.
- Encoding: payload array in the plan's key order, `json_encode(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)`, empty maps as `{}`; base64url without padding, decoded strictly (alphabet, length, re-encode must equal the input: a changed last character must not decode to the same bytes). Signed message = `wfohq.licence.v1.` + b64(payload). Token = b64(payload) . "." . b64(signature).

## D) Site binding

`expected = licences.site_host`, else the host of `companies.site_url`, else bind on the first successful check (`UPDATE … WHERE site_host = ''`, re-read; audit `licence.site_bound` once). A mismatch → 403 `site_mismatch` (the caller already holds a valid key, so nothing leaks); the last refused host is kept in one option and shown on the panel. The owner can reset the binding. The payload's `site` is the bound host.

## E) Endpoint `POST /wp-json/wfo-hq/v1/license/check`

Public route (listed in `public_routes`), protection inside: migrations behind or signer unavailable → 503; HTTPS required (`WFOHQ_LICENCE_ALLOW_HTTP` for tests only) → 403; IP limit 120/10 min (IPv6 by /64, REMOTE_ADDR only); body ≤ 2048 bytes; `Authorization: Bearer <43 chars>` decoding to 32 bytes; IP failures ≥ 20/hour → 429; key limit 12/10 min; lookup by sha256 among active keys; unknown, revoked, malformed or missing key → the same 401 body; body validated (`nonce` 16 bytes, `plugin_version`, `employees`/`daily_workers` ints 0–1,000,000, `wp`/`php` validated not stored, `mode_applied` in full/limited/blocked/setup/none) → 400; site binding; build payload; record checkin + `last_*` in one transaction (single UPDATE, last writer wins); 200 with the raw token as text/plain. `Cache-Control: no-store` everywhere. Checks go to `checkins` only, never `audit_log`; failures only to `rate_hits`.

## F) ModePolicy

| Case | mode | next_mode at |
|---|---|---|
| company archived or no live subscription | blocked | — |
| pending_setup | setup | — |
| trial | full | limited at trial_ends_at |
| active / past_due | full | limited at period_end + grace |
| limited | limited | blocked at period_end + suspend days |
| suspended / cancelled | blocked | — |

If next_at ≤ now or its base date is missing: no next step (`stale`), because statuses are moved by hand until phase 6 and a site must not lock itself while HQ says full. Options `wfohq_grace_days` (7) and `wfohq_suspend_days` (30). Token 7 days, retention 90 days, iat skew 600 s. Features without the `feature.` prefix as booleans, uncontrolled ones omitted; `sub` = slug; `period_end` = Cairo date.

## G) Owner screens

Licence panel on the company page: issue / rotate / revoke / reset binding (each with a reason, and `expected_prefix` so a second tab or a refresh never rotates twice), last check, what HQ would answer now, last 20 checkins. A new key is shown once on a page rendered by the handler itself (no redirect, never stored anywhere). Signing keys page: config status, kids, public keys, fingerprints, the TrustedKeys snippet. Audit: `licence.issued`, `licence.rotated`, `licence.revoked`, `licence.site_bound`, `licence.site_reset`, `signing_key.created`, `signing_key.retired`.

## H) Purge

Daily cron `wfohq_licensing_purge`: checkins older than 90 days and rate windows older than a day, in batches of 1000. Scheduled on activation (and re-scheduled if missing), cleared on deactivation and uninstall.

## I) tools/verify-licence.php

Standalone, no WordPress: `--token=<token|@file|-> --site= --nonce= --key=<kid>=<pub> [--now=]`. Exit 0 prints the payload; exit 1 prints the reason (malformed, unknown_kid, bad_signature, site_mismatch, nonce_mismatch, iat_future, expired, bad_version); 2 usage; 3 no sodium. Reference for phase 4's Token.

## J) Tests

Unit: Base64Url (padding-bit change refused), LicenceKey, ModePolicy table, CheckRequest, Token (every character position changed, site, nonce, exp, iat ±600, unknown kid, missing prefix), payload golden JSON. Integration: schema, issue/rotate/revoke + audit (plain key stored nowhere), endpoint through `rest_do_request` (happy path verified with the stored public key, identical 401s, 429s, site binding, 400s, https, 503 behind), purge on a frozen clock. CI: no-key step, key creation and permission checks, real HTTP + the verify script (valid, changed character, wrong site, wrong nonce, expired).

## K) Risks

Apache/CGI may strip `Authorization` (nginx passes it; never accept the key in the query); losing the key file sends sites to `limited` after 7 days (keep an encrypted offline copy); a leaked key needs a plugin release (spare offline key, Q10); many sites share one IP; Cloudflare breaks REMOTE_ADDR and is_ssl; statuses manual in phase 3.

## L) Open questions for Ahmed (defaults used)

1. Site binding [company site host or first check; mismatch refused; owner can reset]. 2. Revoke = dead key, not blocked [yes]. 3. Old key valid for a while after rotation [no]. 4. After the trial [limited at trial end, no grace]. 5. Suspend 30 days after period end [yes]. 6. Rate limits [12 checks/10 min per key; 20 failed checks/hour per IP; a valid key is never held by its IP]. Should HQ also cap all requests per IP? 7. HTTPS only; Cloudflare? [HTTPS only, REMOTE_ADDR only]. 8. Archived company [signed blocked]. 9. Uncontrolled features [omitted]. 10. Spare offline signing key in the plugin [recommended]. 11. kid naming [year + letter]. 12. Key issued automatically on add company [no; button now, provisioning in phase 7]. 13. Store wp/php versions [no]. 14. period_end as Cairo date [yes].

## Where the code differs from the design

- **The check body carries `site`** (the company site's host, as the plugin sees its own home URL). The design compared the caller's host without saying where it comes from; a server-to-server request has no trustworthy Origin, so the plugin states it and checks that the signed `site` equals its own host. A stolen key used elsewhere therefore gets a licence for the bound site only, which the other site refuses.
- **The last refused host is kept in `licences.refused_host` / `refused_at`**, not in an option per licence (the table was not merged yet, and options would grow without bound).
- **`LicenceStates`** (Application) works out the mode and entitlements once, for both the check and the panel ("what HQ would sign now").
- **Service tests use the real database** (tests/integration/licences.php, licence_check.php, signing_keys.php) instead of unit tests with fakes: the services depend on final services of other modules, and fakes for those would test the fakes. The domain rules (Base64Url, LicenceKey, CheckRequest, ModePolicy, Token, payload JSON) have unit tests.
- **Rate-limit tests call the controller directly on a frozen clock**, so a real 10-minute window cannot end in the middle of a test.
- **`tools/verify-licence.php` does not load the plugin's classes**: it is a second, separate implementation of the check, so CI compares two codebases rather than one with itself.
- **Rate limits changed after review (open question 6):** the design limited every request per IP (120 per 10 minutes, 20 failures per hour). Company sites share one server address, so one broken or revoked site could lock out every company on that server. Now the key is looked up first (one indexed query; guessing a 256-bit key is not a real threat): an active key is held only by its own limit (12 per 10 minutes) and never by its IP; a missing, malformed or inactive key counts as a failure for its IP (IPv6 per /64, IPv4-mapped addresses as IPv4), and after 20 failures in an hour that IP gets 429 for unknown keys without any more writes. The 120-per-IP limit is gone.
- **A check re-reads its licence under lock before signing**, so a rotate or revoke that commits while a check runs is never followed by a token for the old key.
- **The signer rebuilds the key pair from the seed** (the first half of the sodium secret) and compares it with the registered public key; the second half of a sodium secret only repeats the public key, so comparing that alone let a damaged seed sign tokens no site accepts. It also refuses a file inside `WP_CONTENT_DIR`.
- **Requests with `_envelope` get 400** on this route, so the token is always the bare body.
- **`php-stubs/wp-cli-stubs`** joins the dev tools for PHPStan; `FixedRandom` (tests) sits beside `FrozenClock` in Platform.
