<?php
/**
 * Phase 6: invoices, manual payments, effects on the paid period, activation, the billing run, emails and refunds,
 * on a clock the test moves.
 */

use WfoHq\Billing\Application\ActivationService;
use WfoHq\Billing\Application\BillingSettings;
use WfoHq\Billing\Application\BillingTickService;
use WfoHq\Billing\Application\EffectApplier;
use WfoHq\Billing\Application\EmailOutbox;
use WfoHq\Billing\Application\InvoiceService;
use WfoHq\Billing\Application\MailSender;
use WfoHq\Billing\Application\PaymentService;
use WfoHq\Billing\Application\TaxPolicy;
use WfoHq\Billing\Infrastructure\EmailTemplates;
use WfoHq\Billing\Infrastructure\WpdbEffectRepository;
use WfoHq\Billing\Infrastructure\WpdbEmailOutbox;
use WfoHq\Billing\Infrastructure\WpdbInvoiceRepository;
use WfoHq\Billing\Infrastructure\WpdbPaymentRepository;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Companies\Domain\NewCompany;
use WfoHq\Companies\Infrastructure\WpdbCompanyRepository;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\WpdbAuditStore;
use WfoHq\Platform\Audit\WpRequestContext;
use WfoHq\Platform\Clock\FrozenClock;
use WfoHq\Plugin;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\BillingDurations;
use WfoHq\Subscriptions\Infrastructure\WpdbSubscriptionRepository;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "billing\n";
$plugin = Plugin::instance();
wp_set_current_user((int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID);
$p = $wpdb->prefix . 'wfohq_';
$run = strtoupper(wp_generate_password(6, false));
$db = $plugin->db();
$tx = $plugin->transaction();
$clock = new FrozenClock('2027-03-10 08:00:00');
$settings = new class () implements BillingSettings {
    public bool $automation = false;
    public bool $customer = false;
    public bool $trial = true;
    public function automationOn(): bool
    {
        return $this->automation;
    }
    public function customerEmailsOn(): bool
    {
        return $this->customer;
    }
    public function trialInvoiceOn(): bool
    {
        return $this->trial;
    }
    public function renewalLeadDays(): int
    {
        return 7;
    }
    public function initialDueDays(): int
    {
        return 7;
    }
    public function paymentInstructions(): string
    {
        return 'InstaPay: test-account';
    }
};
$tax = new class () implements TaxPolicy {
    public function taxMinor(int $subtotalMinor, int $planVersionId): int
    {
        return 0;
    }
};
$audit = new Audit(new WpdbAuditStore($db), $clock, new WpRequestContext());
$plans = $plugin->plans();
$subs = new SubscriptionService(new WpdbSubscriptionRepository($db), $plans, $tx, $audit, $clock, new BillingDurations(7, 30));
$companies = new CompanyService(new WpdbCompanyRepository($db), $subs, $tx, $audit, $clock);
$invoiceRepo = new WpdbInvoiceRepository($db);
$paymentRepo = new WpdbPaymentRepository($db);
$effects = new EffectApplier($subs, $invoiceRepo, new WpdbEffectRepository($db), $audit, $clock);
$activation = new ActivationService($companies, $plugin->licences(), $subs, $invoiceRepo, $effects, $tx);
$outbox = new EmailOutbox(new WpdbEmailOutbox($db), new EmailTemplates(), $settings, $clock);
$invoices = new InvoiceService($subs, $plans, $companies, $invoiceRepo, $paymentRepo, $effects, $activation, $outbox, $tax, $settings, $tx, $audit, $clock, new WpRequestContext());
$payments = new PaymentService($subs, $companies, $invoiceRepo, $paymentRepo, $effects, $activation, $outbox, $tx, $audit, $clock, new WpRequestContext());
$tick = new BillingTickService($subs, $plans, $companies, $invoices, $invoiceRepo, $paymentRepo, $activation, $outbox, $settings, $tx, $clock);

$base = $plans->version($plans->selectableVersions()[0]['version']->id)->entitlements->all();
$planId = $plans->createPlan('bill_' . strtolower(wp_generate_password(6, false)), 'فوترة', 'Billing test', false, 97);
$versionId = $plans->createVersion($planId, 150000, 1500000, 'EGP', new DateTimeImmutable('-1 hour'), $base);
$newCompany = static function (string $prefix) use ($companies, $versionId): int {
    $slug = $prefix . '-' . strtolower(wp_generate_password(8, false));
    return $companies->add(NewCompany::from($slug, 'Bill ' . $slug, $slug . '@example.com', '', '', ''), $versionId, 'monthly');
};
$checkedIn = static function (int $company) use ($plugin, $wpdb, $p): void {
    $plugin->licences()->issue($company, 'billing test');
    $wpdb->query($wpdb->prepare("UPDATE {$p}licences SET last_check_at = %s WHERE company_id = %d", gmdate('Y-m-d H:i:s'), $company)); // phpcs:ignore
};
$sub = static fn (int $company) => $subs->liveForCompany($company);

// 1. A new company is billing's from the start; its first invoice waits for the setup.
$company = $newCompany('bill');
$s = $sub($company);
wfohq_check($s->isBilling(), 'a new subscription is set by billing');
$first = $invoices->issueInitial($s->id, 'first invoice test');
$inv = $invoices->get($first);
wfohq_same([150000, 'issued', 'initial', null], [$inv->amountMinor, $inv->status->value, $inv->kind->value, $inv->coversStart], 'first invoice: 1,500 EGP, issued, no period yet');
wfohq_check((bool) preg_match('/^INV-2027-\d{5}$/', $inv->number), 'numbered INV-2027-NNNNN in the Cairo year');
wfohq_same(1, wfohq_audit_count('invoice.issued', 'invoice', $first), 'invoice.issued logged');
wfohq_same('invoice.initial_exists', wfohq_error_code(static fn () => $invoices->issueInitial($s->id, 'again')), 'a second first invoice is refused');
wfohq_same('suppressed', $wpdb->get_var($wpdb->prepare("SELECT status FROM {$p}billing_emails WHERE dedupe = %s", 'issued:' . $first)), 'the invoice email is kept, not sent, while emails to companies are off'); // phpcs:ignore

// 2. Partial payment, a repeated submit, and a reference used twice.
$r = $payments->record($first, '1000', 'instapay', 'ip-١٢٣-a-' . $run, '2027-03-10');
wfohq_same([50000, false, ''], [$r['balance_minor'], $r['replayed'], $r['effect']], '1,000 EGP paid, 500 still owed, nothing else changes');
wfohq_same('issued', $invoices->get($first)->status->value, 'the invoice stays issued');
$again = $payments->record($first, '1000', 'instapay', 'IP-123-A-' . $run, '2027-03-10');
wfohq_same([true, $r['payment_id']], [$again['replayed'], $again['payment_id']], 'the same payment submitted twice is recorded once');
wfohq_same('payment.ref_used', wfohq_error_code(static fn () => $payments->record($first, '999', 'instapay', 'IP-123-A-' . $run, '2027-03-10')), 'the same reference with another amount is refused');
wfohq_same('payment.date_invalid', wfohq_error_code(static fn () => $payments->record($first, '1', 'cash', 'C-1-' . $run, '2027-03-11')), 'a payment day in the future is refused');
wfohq_same('payment.method_invalid', wfohq_error_code(static fn () => $payments->record($first, '1', 'credit', 'C-2-' . $run, '2027-03-10')), 'credit is not a method Ahmed can pick');

// 3. Paid in full before the setup: the period waits.
$r = $payments->record($first, '500', 'bank_transfer', 'BT-1-' . $run, '2027-03-10');
wfohq_same([0, 'wait'], [$r['balance_minor'], $r['effect']], 'paid in full; the first period waits for the setup');
wfohq_same(['paid', 'pending_setup', null], [$invoices->get($first)->status->value, $sub($company)->status->value, $sub($company)->periodEnd], 'invoice paid, subscription still waiting');
wfohq_same('waiting', $activation->tryActivate($company), 'activation waits without the first check and the admin');

// 4. Setup done: the first period starts on the Cairo day.
$checkedIn($company);
$companies->confirmAdminAccess($company, 'signed in on a call');
wfohq_same(1, wfohq_audit_count('company.admin_access_confirmed', 'company', $company), 'admin access confirmation logged');
wfohq_same('activated', $activation->tryActivate($company), 'everything in place: the first period starts');
$s = $sub($company);
wfohq_same(['active', '2027-03-09 22:00:00', '2027-04-09 22:00:00', 10], [$s->status->value, $s->periodStart?->format('Y-m-d H:i:s'), $s->periodEnd?->format('Y-m-d H:i:s'), $s->anchor()], 'active from 10 March to 10 April, 00:00 Cairo');
wfohq_same('done', $activation->tryActivate($company), 'a second activation changes nothing');
wfohq_same('activated', $wpdb->get_var($wpdb->prepare("SELECT effect FROM {$p}invoice_effects WHERE invoice_id = %d", $first)), 'the effect is written once'); // phpcs:ignore

// 5. The billing run: dry run first, then for real, never twice.
$clock->set('2027-04-04 08:00:00');
$before = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}invoices WHERE subscription_id = %d", $s->id)); // phpcs:ignore
$report = $tick->tick(false);
wfohq_check(in_array('Bill ' . $companies->get($company)->slug . ': would issue the renewal invoice', $report['actions'], true), 'the dry run reports the renewal invoice');
wfohq_same($before, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}invoices WHERE subscription_id = %d", $s->id)), 'and writes nothing'); // phpcs:ignore
$tick->tick(true);
$tick->tick(true);
$renewals = $invoiceRepo->liveForSubscription($s->id);
wfohq_same(2, count($renewals), 'one renewal invoice, however often the run repeats');
$renewal = end($renewals);
wfohq_same(['renewal', '2027-04-09 22:00:00', '2027-05-09 21:00:00'], [$renewal->kind->value, $renewal->coversStart?->format('Y-m-d H:i:s'), $renewal->coversEnd?->format('Y-m-d H:i:s')], 'it covers 10 April to 10 May (Cairo summer time from late April)');

// 6. Paying the renewal extends the period; an overpayment becomes credit.
$r = $payments->record($renewal->id, '1501', 'instapay', 'IP-REN-1-' . $run, '2027-04-04');
wfohq_same([-100, 'extended'], [$r['balance_minor'], $r['effect']], 'paid 1 EGP over; the period is extended');
wfohq_same('2027-05-09 21:00:00', $sub($company)->periodEnd?->format('Y-m-d H:i:s'), 'the period now ends on 10 May');
wfohq_same(100, $invoices->creditOf($s->id), '1 EGP kept as credit');
wfohq_same('payment.refund_too_large', wfohq_error_code(static fn () => $payments->refund($r['payment_id'], '1502', 'BACK-0-' . $run, 'too much')), 'a refund larger than the payment is refused');
$refund = $payments->refund($r['payment_id'], '1', 'BACK-1-' . $run, 'the extra pound');
wfohq_same(1, wfohq_audit_count('payment.refunded', 'payment', $refund), 'payment.refunded logged');
wfohq_same(['2027-05-09 21:00:00', 0], [$sub($company)->periodEnd?->format('Y-m-d H:i:s'), $invoices->creditOf($s->id)], 'a refund leaves the period alone');
wfohq_same('invoice.has_money', wfohq_error_code(static fn () => $invoices->void($renewal->id, 'try')), 'an invoice with money on it cannot be voided');

// 7. Not paid: past due, limited, suspended; then paid while suspended.
$clock->set('2027-05-04 08:00:00');
$tick->tick(true); // issues the June renewal
$june = $invoiceRepo->liveForSubscription($s->id);
$june = end($june);
wfohq_same('2027-05-09 21:00:00', $june->coversStart?->format('Y-m-d H:i:s'), 'the next renewal is issued 7 days ahead');
foreach ([['2027-05-11 08:00:00', 'past_due'], ['2027-05-18 08:00:00', 'limited'], ['2027-06-10 08:00:00', 'suspended']] as [$at, $expected]) {
    $clock->set($at);
    $tick->tick(true);
    wfohq_same($expected, $sub($company)->status->value, "on {$at} the subscription is {$expected}");
}
wfohq_same(1, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}billing_emails WHERE company_id = %d AND kind = 'status_limited'", $company)), 'one limited-mode email'); // phpcs:ignore
wfohq_same(1, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}billing_emails WHERE company_id = %d AND kind = 'reminder_overdue'", $company)), 'one overdue reminder'); // phpcs:ignore
$r = $payments->record($june->id, '1500', 'cash', 'CASH-JUNE-' . $run, '2027-06-10');
$s = $sub($company);
wfohq_same(['restarted', 'active', '2027-06-09 21:00:00', '2027-07-09 21:00:00'], [$r['effect'], $s->status->value, $s->periodStart?->format('Y-m-d H:i:s'), $s->periodEnd?->format('Y-m-d H:i:s')], 'paid while suspended: a new period from the payment day (summer time)');

// 8. A status set by hand stays until it returns to billing.
$subs->changeStatus($s->id, 'suspended', 'manual test');
wfohq_check(!$sub($company)->isBilling(), 'a status set by hand takes the subscription out of billing');
$tick->tick(true);
wfohq_same('suspended', $sub($company)->status->value, 'the billing run leaves it alone');
$subs->returnToBilling($s->id, 'back to billing');
wfohq_same(['active', true], [$sub($company)->status->value, $sub($company)->isBilling()], 'returned to billing, the paid period decides again');

// 9. Void, and the number stays used.
$other = $newCompany('void');
$voidId = $invoices->issueInitial($sub($other)->id, 'to void');
$invoices->void($voidId, 'wrong plan');
wfohq_same('void', $invoices->get($voidId)->status->value, 'an invoice with no money is voided');
wfohq_same('payment.invoice_void', wfohq_error_code(static fn () => $payments->record($voidId, '1', 'cash', 'C-VOID-' . $run, '2027-06-10')), 'no payment on a void invoice');
$second = $invoices->issueInitial($sub($other)->id, 'after void');
wfohq_check($invoices->get($second)->number !== $invoices->get($voidId)->number, 'a new number after a void');

// 10. A trial: first invoice before it ends, paid during it, the period starts when it ends.
$clock->set('2027-07-01 08:00:00');
$trialCo = $newCompany('trial');
$subs->changeStatus($sub($trialCo)->id, 'trial', 'trial test', new DateTimeImmutable('2027-07-15 08:00:00', new DateTimeZone('UTC')));
wfohq_check($sub($trialCo)->isBilling(), 'starting a trial keeps the subscription in billing');
$clock->set('2027-07-09 08:00:00');
$tick->tick(true);
$trialInvoice = $invoiceRepo->liveInitial($sub($trialCo)->id);
wfohq_check($trialInvoice !== null, 'the first invoice is issued a week before the trial ends');
$r = $payments->record($trialInvoice->id, '1500', 'wallet', 'W-TRIAL-' . $run, '2027-07-09');
$s = $sub($trialCo);
wfohq_same(['restarted', '2027-07-14 21:00:00'], [$r['effect'], $s->periodStart?->format('Y-m-d H:i:s')], 'paid during the trial: the period starts when the trial ends');

// 11. Emails: sent once customer emails are on; a failure is kept and can be retried.
$settings->customer = true;
$outbox->queue('payment_received', 'test-mail-' . wp_generate_password(6, false), 'x@example.com', ['company' => 'X', 'number' => 'N', 'amount' => '1', 'currency' => 'EGP'], null, null);
$failing = new class () implements MailSender {
    public function send(string $to, string $subject, string $body): string
    {
        return 'smtp down';
    }
};
$result = $outbox->deliver(500, $failing);
wfohq_check($result['failed'] >= 1 && $result['sent'] === 0, 'a mail error marks the email failed');
$failedId = (int) $wpdb->get_var("SELECT id FROM {$p}billing_emails WHERE status = 'failed' ORDER BY id DESC LIMIT 1"); // phpcs:ignore
wfohq_same('smtp down', $wpdb->get_var($wpdb->prepare("SELECT last_error FROM {$p}billing_emails WHERE id = %d", $failedId)), 'with the error kept'); // phpcs:ignore
$ok = new class () implements MailSender {
    public function send(string $to, string $subject, string $body): string
    {
        return '';
    }
};
$outbox->deliver(500, $ok);
wfohq_same('sent', $wpdb->get_var($wpdb->prepare("SELECT status FROM {$p}billing_emails WHERE id = %d", $failedId)), 'a failed email is tried again on the next run'); // phpcs:ignore
$settings->customer = false;

// 12. The subscription row is locked while a payment is recorded.
$lockCo = $newCompany('lock');
$lockInvoice = $invoices->issueInitial($sub($lockCo)->id, 'lock test');
$otherDb = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$otherDb->query('START TRANSACTION');
$otherDb->query($otherDb->prepare("SELECT id FROM {$p}subscriptions WHERE id = %d FOR UPDATE", $sub($lockCo)->id)); // phpcs:ignore
$wpdb->query('SET SESSION innodb_lock_wait_timeout = 1');
$wpdb->suppress_errors(true);
$blocked = wfohq_throws(static fn () => $payments->record($lockInvoice, '1500', 'cash', 'LOCK-1-' . $run, '2027-07-09'));
$wpdb->suppress_errors(false);
$otherDb->query('ROLLBACK');
$wpdb->query('SET SESSION innodb_lock_wait_timeout = 50');
wfohq_check($blocked instanceof \WfoHq\Platform\Errors\StorageError, 'recording waits for the subscription lock');
wfohq_same(0, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}payments WHERE source_ref = %s", 'LOCK-1-' . $run)), 'and nothing was saved'); // phpcs:ignore

// 13. A licence check can be the last step: the hook starts the first period (real services, real clock).
$hookCo = $plugin->companies()->add(NewCompany::from('hook-' . strtolower(wp_generate_password(8, false)), 'Hook', 'h@example.com', '', '', ''), $versionId, 'monthly');
$hookInvoice = $plugin->invoices()->issueInitial($plugin->subscriptions()->liveForCompany($hookCo)->id, 'hook test');
$plugin->payments()->record($hookInvoice, '1500', 'cash', 'HOOK-' . $hookCo, gmdate('Y-m-d'));
$plugin->companies()->confirmAdminAccess($hookCo, 'hook test');
$checkedIn($hookCo);
do_action('wfohq_licence_checked', $hookCo);
wfohq_same('active', $plugin->subscriptions()->liveForCompany($hookCo)->status->value, 'after the first check the first period starts');

// 15. Credit moved to another invoice cannot be refunded again.
$clock->set('2027-08-02 08:00:00');
$creditCo = $newCompany('credit');
$creditInitial = $invoices->issueInitial($sub($creditCo)->id, 'credit test');
$over = $payments->record($creditInitial, '2000', 'bank_transfer', 'OVER-' . $run, '2027-08-02');
wfohq_same(-50000, $over['balance_minor'], 'paid 500 EGP over the first invoice');
$checkedIn($creditCo);
$companies->confirmAdminAccess($creditCo, 'credit test');
wfohq_same('activated', $activation->tryActivate($creditCo), 'the first period starts');
$creditRenewal = $invoices->issueRenewal($sub($creditCo)->id, false, 'credit test renewal');
$renewalRows = $paymentRepo->forInvoice($creditRenewal);
wfohq_same(['credit_in', 50000], [$renewalRows[0]->kind->value ?? null, $renewalRows[0]->amountMinor ?? null], 'the 500 EGP moves to the renewal invoice');
wfohq_same('payment.refund_too_large', wfohq_error_code(static fn () => $payments->refund($over['payment_id'], '2000', 'BACK-ALL-' . $run, 'all of it')), 'the whole payment cannot be refunded once 500 of it paid the renewal');
wfohq_check(wfohq_throws(static fn () => $payments->refund($over['payment_id'], '1500', 'BACK-SOME-' . $run, 'what is left')) === null, 'the 1,500 still on the first invoice can be refunded');

// 16. A paid invoice that no longer fits the period changes nothing and its money becomes credit.
$s = $sub($creditCo);
$stale = $creditRenewal; // still owes 1,000 EGP after the credit
$wpdb->query($wpdb->prepare("UPDATE {$p}subscriptions SET period_end = DATE_ADD(period_end, INTERVAL 1 MONTH) WHERE id = %d", $s->id)); // phpcs:ignore -- the period moved some other way
$endBefore = $sub($creditCo)->periodEnd?->format('Y-m-d H:i:s');
$r = $payments->record($stale, '1000', 'cash', 'STALE-' . $run, '2027-08-02');
wfohq_same(['review', $endBefore], [$r['effect'], $sub($creditCo)->periodEnd?->format('Y-m-d H:i:s')], 'the period is left alone');
wfohq_same(1, wfohq_audit_count('invoice.needs_review', 'invoice', $stale), 'invoice.needs_review logged');
wfohq_same(150000, $invoices->creditOf($s->id), 'all 1,500 EGP on it (the 1,000 paid and the 500 credit) is kept as credit');

// 17. A first invoice paid before setup still counts when a trial is started by hand.
$trial2 = $newCompany('trial2');
$t2Invoice = $invoices->issueInitial($sub($trial2)->id, 'trial strand test');
wfohq_same('wait', $payments->record($t2Invoice, '1500', 'cash', 'T2-' . $run, '2027-08-02')['effect'], 'paid before setup: the period waits');
$subs->changeStatus($sub($trial2)->id, 'trial', 'trial after payment', new DateTimeImmutable('2027-08-16 08:00:00', new DateTimeZone('UTC')));
$checkedIn($trial2);
$companies->confirmAdminAccess($trial2, 'trial strand test');
wfohq_same('activated', $activation->tryActivate($trial2), 'the trial is set up');
wfohq_same('2027-08-15 21:00:00', $sub($trial2)->periodStart?->format('Y-m-d H:i:s'), 'and the paid period starts when the trial ends');

// 18. The billing button applies only while automation is on, under the run lock.
$realCron = new \WfoHq\Billing\Infrastructure\BillingCron($plugin->billingTick(), $plugin->billingOutbox(), $plugin->invoices(), new WpdbPaymentRepository($db), new WpdbEffectRepository($db), new \WfoHq\Billing\Infrastructure\BillingSettingsReader(), $db, $plugin->clock());
update_option('wfohq_billing_automation', '0');
$report = $realCron->runOnce(true);
wfohq_same(false, $report['apply'] ?? null, 'asking to apply with automation off is only a dry run');
$wpdb->get_var("SELECT GET_LOCK('wfohq_billing_tick', 0)");
$otherDb2 = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
wfohq_same('0', (string) $otherDb2->get_var("SELECT GET_LOCK('wfohq_billing_tick', 0)"), 'a second run cannot take the lock');
$wpdb->get_var("SELECT RELEASE_LOCK('wfohq_billing_tick')");

// 19. Emails queued while sending was on stay unsent once it is switched off; a send that died is tried again.
$settings->customer = true;
$dedupe = 'off-test-' . $run;
$outbox->queue('payment_received', $dedupe, 'y@example.com', ['company' => 'Y', 'number' => 'N', 'amount' => '1', 'currency' => 'EGP'], null, null);
$settings->customer = false;
$outbox->deliver(500, $ok);
wfohq_same('suppressed', $wpdb->get_var($wpdb->prepare("SELECT status FROM {$p}billing_emails WHERE dedupe = %s", $dedupe)), 'switched off before the run: not sent'); // phpcs:ignore
$wpdb->insert($p . 'billing_emails', ['kind' => 'test', 'dedupe' => 'stale-' . $run, 'recipient' => 'z@example.com', 'subject' => 'S', 'body' => 'B', 'status' => 'sending', 'to_customer' => 0, 'attempts' => 1, 'claimed_at' => $clock->now()->modify('-2 hours')->format('Y-m-d H:i:s'), 'created_at' => $clock->now()->format('Y-m-d H:i:s')]);
$outbox->deliver(500, $ok);
wfohq_same('sent', $wpdb->get_var($wpdb->prepare("SELECT status FROM {$p}billing_emails WHERE dedupe = %s", 'stale-' . $run)), 'a send that never finished is sent on a later run'); // phpcs:ignore

// 20. Sent emails are kept a year.
$wpdb->insert($p . 'billing_emails', ['kind' => 'test', 'dedupe' => 'old-' . $run, 'recipient' => 'o@example.com', 'subject' => 'S', 'body' => 'B', 'status' => 'sent', 'to_customer' => 0, 'created_at' => $clock->now()->modify('-400 days')->format('Y-m-d H:i:s')]);
$outbox->purgeOld();
wfohq_same(0, (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}billing_emails WHERE dedupe = %s", 'old-' . $run)), 'an email sent more than a year ago is deleted'); // phpcs:ignore

// 14. Only HQ managers reach the billing forms.
wfohq_die_throws();
$subscriber = wp_insert_user(['user_login' => 'billsub' . wp_generate_password(5, false), 'user_pass' => wp_generate_password(20), 'role' => 'subscriber']);
wp_set_current_user((int) $subscriber);
$_POST = ['invoice_id' => (string) $first, '_wpnonce' => wp_create_nonce('wfohq_payment_record_' . $first)];
$_REQUEST = $_POST;
$denied = wfohq_throws(static fn () => do_action('admin_post_wfohq_payment_record'));
wfohq_check($denied !== null && str_contains($denied->getMessage(), 'wp_die'), 'a user without wfohq_manage cannot record a payment');
$_POST = [];
$_REQUEST = [];
wp_delete_user((int) $subscriber);
wfohq_finish();
