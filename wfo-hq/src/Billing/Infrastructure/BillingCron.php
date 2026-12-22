<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\BillingTickService;
use WfoHq\Billing\Application\EffectRepository;
use WfoHq\Billing\Application\EmailOutbox;
use WfoHq\Billing\Application\InvoiceService;
use WfoHq\Billing\Application\PaymentRepository;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Db;
use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\Money\Minor;
use WfoHq\Platform\Security\Capabilities;

/**
 * The hourly billing run and the daily summary to Ahmed. One run at a time (a MySQL named lock), and nothing while
 * the database is behind the code.
 */
final class BillingCron
{
    public const TICK = 'wfohq_billing_tick';
    public const SUMMARY = 'wfohq_billing_summary';
    public const SUMMARY_OFF_META = 'wfohq_billing_summary_off';
    private const LOCK = 'wfohq_billing_tick';

    public function __construct(
        private readonly BillingTickService $tick,
        private readonly EmailOutbox $outbox,
        private readonly InvoiceService $invoices,
        private readonly PaymentRepository $payments,
        private readonly EffectRepository $effects,
        private readonly BillingSettingsReader $settings,
        private readonly Db $db,
        private readonly Clock $clock,
    ) {
    }

    public static function schedule(): void
    {
        if (wp_next_scheduled(self::TICK) === false) {
            wp_schedule_event(time() + 300, 'hourly', self::TICK);
        }
        if (wp_next_scheduled(self::SUMMARY) === false) {
            $next = new \DateTimeImmutable('tomorrow 08:00', new \DateTimeZone('Africa/Cairo'));
            wp_schedule_event($next->getTimestamp(), 'daily', self::SUMMARY);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::TICK);
        wp_clear_scheduled_hook(self::SUMMARY);
    }

    public function run(): void
    {
        try {
            $report = $this->runOnce($this->settings->automationOn());
            foreach ($report['errors'] ?? [] as $error) {
                error_log('Workforce One HQ billing: ' . $error); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
        } catch (\Throwable $e) {
            error_log('Workforce One HQ: billing run failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * One billing run under the lock: the hourly job and Ahmed's button both come here. Applies only when automation
     * is on, whatever the caller asked. null when another run holds the lock or the database is behind the code.
     *
     * @return array{apply: bool, at: string, looked_at: int, actions: list<string>, errors: list<string>}|null
     */
    public function runOnce(bool $apply): ?array
    {
        if (!Migrations::isCurrent()) {
            return null;
        }
        if ((int) $this->db->var('SELECT GET_LOCK(%s, 0)', self::LOCK) !== 1) {
            return null;
        }
        try {
            $report = $this->tick->tick($apply && $this->settings->automationOn());
            update_option(BillingSettingsReader::LAST_TICK, $report, false);
            $this->outbox->deliver(50, new WpMailSender());
            return $report;
        } finally {
            $this->db->var('SELECT RELEASE_LOCK(%s)', self::LOCK);
        }
    }

    /** One plain email a day to each HQ manager who has not turned it off: what is owed, what came in, what failed. */
    public function summary(): void
    {
        if (!Migrations::isCurrent()) {
            return;
        }
        try {
            $now = $this->clock->now();
            $overdue = $this->invoices->page('overdue', '', 1);
            $waiting = $this->invoices->page('issued', '', 1);
            $received = 0;
            $count = 0;
            foreach ($this->payments->since($now->modify('-1 day'), 500) as $payment) {
                $received += $payment->amountMinor;
                $count++;
            }
            $last = get_option(BillingSettingsReader::LAST_TICK);
            $errors = is_array($last) && is_array($last['errors'] ?? null) ? count($last['errors']) : 0;
            $lines = [
                sprintf('Invoices waiting for payment: %d (of them overdue: %d)', $waiting['total'], $overdue['total']),
                sprintf('Money recorded in the last 24 hours: %s EGP in %d entries', Minor::format($received), $count),
                sprintf('Paid invoices that no longer fit the paid period (kept as credit, please look): %d', $this->effects->reviewedSince($now->modify('-1 day'))),
                sprintf('Billing emails that could not be sent: %d', $this->outbox->failedCount()),
                sprintf('Errors in the last billing run: %d', $errors),
                sprintf('Billing automation: %s', $this->settings->automationOn() ? 'on' : 'off (dry run)'),
                '',
                admin_url('admin.php?page=' . InvoicesPage::SLUG),
            ];
            $this->outbox->purgeOld();
            $mail = new WpMailSender();
            foreach (get_users(['capability' => Capabilities::MANAGE, 'fields' => ['ID', 'user_email']]) as $user) {
                if (get_user_meta((int) $user->ID, self::SUMMARY_OFF_META, true) === '1' || !is_email($user->user_email)) {
                    continue;
                }
                $mail->send((string) $user->user_email, 'Workforce One HQ: billing today', implode("\n", $lines) . "\n");
            }
        } catch (\Throwable $e) {
            error_log('Workforce One HQ: billing summary failed: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }
}
