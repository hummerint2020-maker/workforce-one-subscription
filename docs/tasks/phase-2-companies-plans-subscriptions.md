# Phase 2: companies, plans, subscriptions (design)

Issue #2. Architecture: PLAN.md «المعمارية». Saved before implementation, as CLAUDE.md asks.

## A) Modules

Dependencies go one way: **Plans ← Subscriptions ← Companies.** Companies calls Subscriptions and Plans; Subscriptions calls Plans; Plans calls nobody. A rule that needs a company and its subscription (archiving) lives in `CompanyService`, so Subscriptions never calls Companies.

- **Plans** owns `plans`, `plan_versions`, `plan_entitlements`. A used version is marked by `plan_versions.first_used_at`, written only by Plans through `PlanService::claimForSubscription()` inside the caller's transaction.
- **Subscriptions** owns `subscriptions`, `company_overrides`, and the effective entitlements (`EntitlementsService::forCompany()`, the plan's `Entitlements::forCompany()`). It reads a version only through `PlanService`.
- **Companies** owns `companies`.

`tests/boundaries.json` lists table owners and `depends`; new rule **B8**: a module may use `WfoHq\<Other>\` only if `<Other>` is in its `depends`.

Files (under `wfo-hq/src/`):

- Plans: `Domain/{PlanCode, Plan, PlanVersion, EntitlementCatalog, EntitlementSet}`, `Application/{PlanRepository, PlanService}`, `Infrastructure/{WpdbPlanRepository, PlansModule, PlansPage, PlansActions}`.
- Companies: `Domain/{Slug, CompanyStatus, NewCompany, Company}`, `Application/{CompanyRepository, CompanyService}`, `Infrastructure/{WpdbCompanyRepository, CompaniesModule, CompaniesPage, CompaniesActions}`.
- Subscriptions: `Domain/{SubscriptionStatus, BillingCycle, Subscription, Override, EffectiveEntitlements}`, `Application/{SubscriptionRepository, OverrideRepository, SubscriptionService, OverrideService, EntitlementsService}`, `Infrastructure/{WpdbSubscriptionRepository, WpdbOverrideRepository, SubscriptionsModule, SubscriptionPanel, SubscriptionsActions}`.
- Platform: `Admin/{AdminAction, Input, Flash, Time}`, `Money/Minor`, `Transaction::inTransaction()`, `Db::escLike()`.

## B) Migrations (LATEST = 5)

Assumes HQ's own server: MySQL 8.0+ or MariaDB 10.6+ (all features below also work on MySQL 5.7 / MariaDB 10.2+). No real foreign keys (module coupling, locking, restores); integrity from services + integration tests. Status columns are VARCHAR. InnoDB, site charset.

- `0002_create_plans`: `plans` (code unique), `plan_versions` (unique plan_id+version; prices BIGINT UNSIGNED minor; currency CHAR(3); valid_from; retired_at; first_used_at; created_at; updated_at), `plan_entitlements` (PK plan_version_id+ent_key, value VARCHAR(32)).
- `0003_create_companies`: slug unique VARCHAR(31), name, contact_email, contact_phone, status (default pending), site_url, server_code, admin_invite_status (default not_sent), admin_invite_sent_at, notes, created_at, updated_at.
- `0004_create_subscriptions`: the plan's columns + `live_company_id` STORED generated `IF(status='cancelled', NULL, company_id)` with a UNIQUE key: one live subscription per company, enforced by the database. `company_overrides`: plan columns + `created_at`, `ended_at`, `ended_by` (ending early keeps the original expiry).
- `0005_seed_placeholder_plans`: INSERT IGNORE basic/pro/business (sort 10/20/30, not public), version 1 (0 EGP), entitlements: max_employees 25/100/300, max_daily_workers 10/50/150, all 35 `feature.*` = 1. The feature list is written out in the migration (a merged migration never changes).

**Used version cannot be edited (race-safe):** `updateVersion` and `retireVersion` lock the version row `FOR UPDATE` and refuse when `first_used_at` is set; `claimForSubscription` locks the same row, checks it is selectable and sets `first_used_at`. Both serialize on one row; no COUNT, no phantoms. **Lock order:** companies → subscriptions → plan_versions → overrides.

## C) Domain rules

- **Slug:** `^[a-z][a-z0-9-]{1,27}$`, no trailing `-`, no `--`, not reserved (www, hq, admin, api, app, mail, staging, test); never changes. Stricter than `tools/new_company.sh` (31 chars): the script makes Linux user `wfo-<slug>` and MySQL user `wfo_<slug>`, both capped at 32 characters, so 29+ fails halfway. The script fix is a separate PR in Saas-workforceone-app, on Ahmed's word.
- Fields: name 1–190; email valid; phone `^[0-9+ ()-]{0,32}$`; site_url empty or https URL; server_code `^[a-z0-9-]{0,32}$`; notes ≤ 2000; currency in `['EGP']`; prices integers ≥ 0.
- **Company status by hand:** pending → provisioning, live, failed, archived; provisioning → live, failed; failed → pending, archived; live → archived; archived final. Live needs a site_url. Archiving cancels a `pending_setup` subscription in the same transaction and is refused if the subscription is in any other live status.
- **Subscription status by hand:** pending_setup → trial, cancelled (trial sets trial_ends_at, default now + 14 days); trial → limited, suspended, cancelled; active → past_due, limited, suspended, cancelled; past_due / limited / suspended → active, any other of the four, cancelled; cancelled final. Active needs period_start (activation is phase 6). Every manual change needs a reason (3–255).
- **Entitlements:** limits integers 0–1,000,000; features '0' / '1' ('1' = the company admin may turn it on, '0' = forced off). A version holds the complete set. `EffectiveEntitlements::resolve(base, overrides, now)`: an override is active while not ended and `now < expires_at`; an active override **replaces** the plan value; unknown stored keys are dropped; a catalog feature missing from an old version reads `null` (HQ does not control it).

## D) Services and audit

`company.created`, `subscription.created`, `company.status_changed`, `subscription.status_changed`, `plan.created`, `plan.updated`, `plan_version.created`, `plan_version.updated`, `plan_version.retired`, `override.added`, `override.ended`. Each in the same transaction as its change. DomainError codes per operation (e.g. `company.slug_taken`, `plan_version.in_use`, `subscription.needs_activation`).

## E) Screens

Menu under `wfo-hq`: Companies (list with status filter, search, 20 per page; add; company page with status form and the subscription panel: status form, effective entitlements table, overrides), Plans (list, plan page with versions, new version by copying, edit an unused version, retire). All handlers on `admin_post_wfohq_*` through `AdminAction::guard()` (capability, then nonce), Post/Redirect/Get with a flash notice.

## F) Tests

Unit: slug, status matrices, catalog, entitlement set, effective entitlements (no override, raise, lower, feature off, expired, ended, `now == expires_at`, missing feature null, stale key), plan version rules, Minor, EntitlementsService with fakes. Integration: phase 2 schema + seed (run twice), add company (transaction, audit, retired version, duplicate slug), used-version refusal incl. a race with a second connection, overrides + expiry, admin handlers' capability and nonce refusals. CI runs integration on MySQL 8.0 and MariaDB 10.11.

## G) Risks

Feature list copied from the company plugin (drift: new features read as not controlled until the catalog is updated); absolute overrides may lower limits after a plan change (phase 6 must show them); "all features allowed" must be decided before selling; slug script needs fixing; domain messages English only.

## H) Open questions for Ahmed (defaults used until he answers)

1. Which features each plan includes? [All 35 allowed in every plan.]
2. Override replaces or adds? [Replaces, absolute value; the screen shows plan and effective values.]
3. Can an override lower a limit or turn a feature off? [Yes.] Expiry required? [Yes.]
4. Archived final? [Yes.] Live needs site URL? [Yes.]
5. Manual activation before phase 6? [No; trial by hand only.]
6. Reserved slugs and the 28-character limit + script fix? [As above.]
7. Several active versions of one plan? [Yes, until retired.]
8. Currency? [EGP only.] Unlimited? [No; a big number.]
9. Seeded plans public? [No.] Unique contact email? [No.]
10. Edit company details form? [Not in this phase.]
11. Admin language? [English with `__()`.]

## Where the code differs from this design

- **Retiring a used version is allowed.** §B says retire refuses a used version; the code lets Ahmed retire it (new companies can no longer take it, companies already on it keep it). That is the purpose of retiring; refusing would leave old prices offered forever.
- Lock order in add-company is companies → plan_versions → subscriptions (the version is claimed before the subscription row is inserted). Nothing takes them in the other order, so it cannot deadlock.
- Review fixes: override audit entries name the entitlement under `entitlement` (a detail named `key` was redacted as a secret); a refused version or plan form keeps the ticked features and the public box; ending an exception audits only when that call ended it (no false second entry when add and end cross); B8 also reads grouped `use WfoHq\{…}`; B1 also refuses network, database, file and process functions; the seed throws if a row cannot be read back; a typed `http://` site address gets a clear error instead of being dropped.
