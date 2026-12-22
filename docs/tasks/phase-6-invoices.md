# Phase 6: invoices and manual payment (design)

Issue #6. Architecture: PLAN.md «المعمارية». Saved before implementation, as CLAUDE.md asks. Owner decisions: the 22 leans Ahmed approved on Dec 21 2026 ("تمام مع كله عدا paymob يدوي حاليا"): payment is manual only, prices are 0 placeholders kept in plan versions, no tax until the accountant answers, EGP only, grace 7 / suspend 30, trial 14 days set by hand and limited at once when it ends, plan change at renewal only, month-end rule in Cairo time, a new period from the payment day after a suspension, overpayment becomes credit for the next invoice, refunds by hand.

## 1. Data model (new module **Billing**; migrations 0010–0015, `Migrations::LATEST = 15`)

Money is integer piastres (`Platform\Money\Minor`), columns end in `_minor`, currency `CHAR(3)` EGP only. InnoDB, no foreign keys, `CREATE TABLE IF NOT EXISTS`.

- **0010 `wfohq_invoices`**: `id`, `number` (ascii, unique), `company_id`, `subscription_id`, `kind` (`initial` | `renewal`), `plan_version_id`, `billing_cycle`, `covers_start`/`covers_end` (DATETIME NULL: renewal fixed at issue, initial filled when its effect applies), `subtotal_minor`, `tax_minor`, `amount_minor`, `currency`, `status` (`issued` | `paid` | `void`), `issued_at`, `due_at`, `paid_at`, `voided_at`, `void_reason`, `renewal_key` (`<subscription_id>:<covers_start unix>`), generated `renewal_live` (NULL when void) **unique**, generated `initial_live` (subscription_id for a live initial invoice) **unique**, `created_by`, `created_at`, `updated_at`; keys `renewal_key`, `(subscription_id,id)`, `(company_id,id)`, `(status,due_at)`. One live renewal per period, one live initial invoice per subscription. The cron skips a period if any row has that `renewal_key`, void ones included; a reissue after a void is by hand only.
- **0011 `wfohq_payments`**: `id`, `invoice_id`, `subscription_id`, `company_id`, `kind` (`payment` | `refund` | `credit_out` | `credit_in`), signed `amount_minor`, `currency`, `method` (`bank_transfer` | `instapay` | `wallet` | `cash` | `other` | `credit`), `source` (`manual` | `credit`; `paymob` in phase 8), `source_ref` (ascii_bin, normalised), `refund_of_payment_id`, `received_at`, `note`, `recorded_by`, `created_at`; **unique `(source, source_ref)`**. Rows are never updated or deleted. Credit moves as paired rows `OUT:<from>:<to>` / `IN:<from>:<to>` with source `credit`.
- **0012 `wfohq_invoice_effects`**: `invoice_id` PK, `subscription_id`, `effect` (`activated` | `extended` | `restarted` | `none_cancelled`), `before_json`, `after_json`, `applied_at`, `applied_by`. A row means the effect was applied; it is never applied again.
- **0013 `wfohq_invoice_counters`**: `series` (Cairo year) PK, `last_value`.
- **0014 `wfohq_billing_emails`** (outbox): `company_id`, `invoice_id`, `kind`, `dedupe` unique, `recipient`, `subject`, `body`, `status` (`queued` | `sending` | `sent` | `failed` | `suppressed`), `attempts`, `last_error`, `created_at`, `sent_at`.
- **0015 alter `wfohq_subscriptions`** (table stays Subscriptions'): `status_source` (`billing` | `manual`, default `manual`), `anchor_day`, `trial_started_at`, `next_plan_version_id`, `next_billing_cycle`, keys `(status_source,status,period_end)`, `(status_source,trial_ends_at)`. Each column/index checked in `information_schema` first (safe twice). Backfill: `status_source='billing'` only where `status='pending_setup'`.
- `tests/boundaries.json`: the five tables belong to Billing; Billing depends on Licensing, Companies, Subscriptions, Plans; nothing depends on Billing.

## 2. Domain rules (pure PHP)

- **`Subscriptions\Domain\BillingPeriod`**: boundaries are Cairo dates at 00:00, stored UTC, start inclusive, end exclusive. `first(instant, cycle)` → start, end, anchor (day of month). `next(boundary, anchor, cycle)` → +1 or +12 months, day `min(anchor, days in month)`. The anchor is stored so 31 Jan → 28 Feb → 31 Mar. DST start (00:00 missing) is computed once and stored.
- **`Subscriptions\Domain\Standing::of(sub, durations, now)`**: cancelled → Cancelled; pending_setup → PendingSetup; paid coverage: before end Active, before end+grace PastDue, before end+suspend Limited, else Suspended; trial only: before trial end Trial, before trial end+suspend TrialEnded (no grace), else Suspended. `storedStatus()` maps TrialEnded to `limited` (no new status word). Equality goes to the later state.
- **Licensing `ModePolicy`**: unchanged for `manual` rows. For `billing` rows it uses Standing: PendingSetup → setup; Trial → full, next limited at trial end; TrialEnded → limited, next blocked at trial end+suspend; Active/PastDue → full, next limited at end+grace; Limited → limited, next blocked at end+suspend; Suspended/Cancelled → blocked. Payload `status` = Standing's stored status. Licensing still reads only `SubscriptionService`.
- **Renewal**: covers_start = period_end, covers_end = `next(...)` with `next_plan_version_id ?? plan_version_id` and `next_billing_cycle ?? billing_cycle`; subtotal = that version's price. The plan change is scheduled by hand (version claimed at scheduling), applied with the renewal effect; a downgrade below the last reported employees or daily workers is refused at scheduling.
- **Invoice math**: balance = amount − Σ signed payments (negative = credit); `issued → paid` when the balance first reaches ≤ 0 and stays paid; a refund never reopens it or shortens coverage. Void only with net payments 0 and no effect row, reason 3–255 chars. Tax from a `TaxPolicy` (default 0). Numbers `INV-YYYY-NNNNN`, gapless per Cairo year.
- **Payments**: amount > 0 up to 999,999,999.99 parsed by `Minor::parse`; `SourceRef::normalise` (trim, Arabic-Indic digits → ASCII, collapse spaces, uppercase, `[A-Z0-9][A-Z0-9 ._:/-]{0,99}`, `OUT:`/`IN:`/`REFUND:` reserved); received date not in the future, at most 366 days back.
- **`Billing\Domain\EffectRule::decide`**: renewal, not suspended, `period_end == covers_start` → extended; renewal while suspended → restarted from the payment day; renewal whose covers_start no longer matches → Review (no change, payment kept as credit); initial, pending_setup → activated when activation is ready, otherwise Wait; initial during a trial → restarted at max(today, trial end); initial after the trial → restarted today; cancelled → none_cancelled.
- **Activation (6.3)**: first successful check (`licences.last_check_at` set) + admin access (`admin_invite_status` sent/accepted/confirmed) + paid initial invoice or trial + company not archived. A trial started before setup is moved forward by the setup delay; trials from before the upgrade are not moved.

## 3. Application services

Lock order: companies → subscriptions → plan_versions → invoice_counters → invoices (id ascending) → payments → invoice_effects. Every money or state change goes through `Audit->record()` in the same transaction (`renewal_key` is audited as `period`, because Audit redacts names containing "key").

- `SubscriptionService` adds `lockForBilling`, `activatePeriod`, `activateTrial`, `extendCoverage` (compare-and-set on `period_end`), `restartPeriod`, `applyStanding`, `startTrial`, `scheduleChange`/`cancelScheduledChange`, `returnToBilling`, `billingCandidates`; the existing `changeStatus` sets `status_source='manual'`.
- `CompanyService::confirmAdminAccess`.
- `Billing\Application`: `InvoiceService` (`issueInitial`, `issueRenewal`, `void`, reads), `PaymentService` (`record` with replay of the same ref/invoice/amount, `refund`), `EffectApplier::applyOnce`, `ActivationService` (`conditions`, `tryActivate`), `BillingTickService::tick(apply, now)` (activation, trial initial invoice, renewal at period_end − lead, standing, reminders; per company in its own transaction; dry run writes nothing), `EmailOutbox` (`enqueue` in the transaction, `deliver` outside), `SummaryService`. `Db::insertUnlessDuplicate` (`ON DUPLICATE KEY UPDATE id = id`).

## 4. Infrastructure

Menu "Invoices" (`wfo-hq-invoices`, list + detail) and "Billing settings" (`wfo-hq-billing`); billing panel on the company page; every action through `AdminAction::run` (capability `wfohq_manage`, nonce per object); cron `wfohq_billing_tick` hourly under `GET_LOCK` (skipped while migrations are behind) and `wfohq_billing_summary` daily 08:00 Cairo; WP-CLI `wp wfo-hq billing tick [--dry-run]` and `billing summary --send`; `wfohq_licence_checked` action fired by the check controller after a 200 calls `tryActivate`; emails plain text through `wp_mail`, From from settings; tax through filter `wfohq_invoice_tax_minor` (default 0).

## 5. Safe by default

- Existing non-pending subscriptions become `manual`: cron, Standing and reminders ignore them; their licence behaves exactly as in phase 3. "Return to billing" moves one over by hand.
- `wfohq_billing_automation` is off: the tick is a dry run (no invoices, no status writes, no emails), its plan shown on the settings page and in the daily summary.
- `wfohq_billing_customer_emails` is off: customer emails are stored as `suppressed`; only the daily summary to `wfohq_manage` holders goes out (opt-out per user).
- Still live while off: Ahmed's own actions (issue, record payment and its effect, activate) and activation of billing-managed pending rows on the first check.
- The cron never issues a zero-amount invoice; the summary warns.

## 6. Tests

Unit: BillingPeriod (anchors 1/15/28–31 over 24 months, yearly 29 Feb, DST day), Standing (every boundary), ModePolicy billing branch, EffectRule, Balance, SourceRef, InvoiceNumber, InvoiceAmounts, ActivationConditions, MigrationFiles (LATEST 15).
Integration (`wp eval-file tests/integration/run.php`): schema + 0015 twice + backfill; invoices (issue, duplicate renewal, void/reissue, counter without gaps, no auto zero); payments (partial, full, overpayment → credit → next invoice, refund limits, replay, ref_used, void refused, forced audit failure saves nothing); effects (extend once, early payment + duplicate → one extension, limited → extend, suspended → restart, plan change at renewal, Review); activation; billing tick through every state with a frozen clock, manual rows untouched, dry run writes nothing, emails suppressed/queued/sent, reminder dedupe; admin handlers refuse without capability or nonce; licence payload for billing rows.
Race (acceptance): a held `FOR UPDATE` on the subscription makes `record` time out with nothing written, then one retry gives 1 payment, 1 effect, period_end + one cycle, and the cron plus the same ref again give no second extension; `tests/billing_race.sh` runs 20 rounds of two parallel duplicate payments and a tick.

## 7. Risks

WP-Cron needs traffic (recommend a system cron; the summary warns when the last tick is over 2 h old). For billing rows the licence follows coverage at once, so wrong durations change what sites are told (warned and audited on save). Cairo-time arithmetic is the riskiest pure code. The payments table is a ledger (sum by kind). Mail deliverability (SPF/DKIM) before turning customer emails on. Zero prices: renewals are skipped while prices are 0. Proof of payment is a text reference only. Invoice number format needs the accountant.

## 8. Open questions for Ahmed (defaults in use)

1. Invoice numbers: `INV-YYYY-NNNNN`, yearly, gapless.
2. Zero-price invoices: never by the cron; by hand allowed and paid at once.
3. Customer notices: issued, due day, day after, 2 days before grace ends, payment received, limited, suspended; off until turned on.
4. Email language: Arabic then English in one mail.
5. Admin access condition: invite sent (phase 7) or the "admin has access" button.
6. Trial clock: moved forward by the setup delay.
7. Initial invoice for a trial: issued 7 days before the trial ends when automation is on.
8. Paying during a trial: the paid period starts at the trial end.
9. After a trial with no payment: suspended at trial end + 30.
10. Refunds don't shorten coverage.
11. Due dates: renewal at period end; initial at issue + 7 days.
12. No proof-of-payment upload in phase 6.
13. Sent emails kept 365 days.
14. Daily summary 08:00 Cairo to every `wfohq_manage` holder not opted out.
15. From: WordPress default address, name "Workforce One", editable.
16. An old renewal paid after a restart: kept as credit and flagged.

## 9. Screens (mockup first)

Invoices list; invoice detail with payments, record-payment, refund and void forms; billing panel on the company page; billing settings; daily summary and customer invoice email previews; the warning on the existing subscription status form.
