<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\ActivationService;
use WfoHq\Billing\Application\EmailOutbox;
use WfoHq\Billing\Application\InvoiceService;
use WfoHq\Billing\Application\PaymentService;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Input;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Money\Minor;

/** The billing forms. Every nonce names the object it changes. */
final class BillingActions
{
    private const COMPANY_PAGE = 'wfo-hq-companies';

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly ActivationService $activation,
        private readonly CompanyService $companies,
        private readonly BillingCron $cron,
        private readonly EmailOutbox $outbox,
    ) {
    }

    public function recordPayment(): void
    {
        $invoice = self::posted('invoice_id');
        AdminAction::run('wfohq_payment_record_' . $invoice, function (Input $in) use ($invoice): string {
            $result = $this->payments->record($invoice, $in->text('amount'), $in->text('method'), $in->text('source_ref'), $in->text('received_on'), $in->text('note'));
            if ($result['replayed']) {
                return __('This payment was already recorded; nothing changed.', 'wfo-hq');
            }
            $message = $result['balance_minor'] > 0
                ? sprintf(__('Payment recorded. Still owed: %s EGP.', 'wfo-hq'), Minor::format($result['balance_minor']))
                : __('Payment recorded. The invoice is paid.', 'wfo-hq');
            return $message . self::effectText($result['effect']);
        }, InvoicesPage::url($invoice));
    }

    public function refund(): void
    {
        $payment = self::posted('payment_id');
        $invoice = self::posted('invoice_id');
        AdminAction::run('wfohq_payment_refund_' . $payment, function (Input $in) use ($payment): string {
            $this->payments->refund($payment, $in->text('amount'), $in->text('source_ref'), $in->text('reason'));
            return __('Refund recorded. The paid period did not change; change the status by hand if needed.', 'wfo-hq');
        }, InvoicesPage::url($invoice));
    }

    public function void(): void
    {
        $invoice = self::posted('invoice_id');
        AdminAction::run('wfohq_invoice_void_' . $invoice, function (Input $in) use ($invoice): string {
            $this->invoices->void($invoice, $in->text('reason'));
            return __('Invoice voided.', 'wfo-hq');
        }, InvoicesPage::url($invoice));
    }

    public function issueInitial(): void
    {
        $subscription = self::posted('subscription_id');
        $company = self::posted('company_id');
        AdminAction::run('wfohq_invoice_initial_' . $subscription, function (Input $in) use ($subscription): string {
            $id = $this->invoices->issueInitial($subscription, $in->text('reason'));
            return $id > 0 ? __('First invoice issued.', 'wfo-hq') : __('No invoice: the price is 0.', 'wfo-hq');
        }, self::companyPage($company));
    }

    public function issueRenewal(): void
    {
        $subscription = self::posted('subscription_id');
        $company = self::posted('company_id');
        AdminAction::run('wfohq_invoice_renewal_' . $subscription, function (Input $in) use ($subscription): string {
            $id = $this->invoices->issueRenewal($subscription, false, $in->text('reason'));
            if ($id === null) {
                throw new DomainError('invoice.renewal_exists', 'The renewal invoice for the next period already exists, or its price is 0.');
            }
            return __('Renewal invoice issued.', 'wfo-hq');
        }, self::companyPage($company));
    }

    public function confirmAdmin(): void
    {
        $company = self::posted('company_id');
        AdminAction::run('wfohq_company_admin_confirm_' . $company, function (Input $in) use ($company): string {
            $this->companies->confirmAdminAccess($company, $in->text('reason'));
            return __('Admin access confirmed.', 'wfo-hq') . self::activationText($this->activation->tryActivate($company, get_current_user_id()));
        }, self::companyPage($company));
    }

    public function activate(): void
    {
        $company = self::posted('company_id');
        AdminAction::run('wfohq_billing_activate_' . $company, function () use ($company): string {
            $result = $this->activation->tryActivate($company, get_current_user_id());
            if ($result === 'waiting') {
                throw new DomainError('billing.not_ready', 'Not everything is in place yet: see the list above.');
            }
            return trim(self::activationText($result));
        }, self::companyPage($company));
    }

    public function runNow(): void
    {
        AdminAction::run('wfohq_billing_run', function (Input $in): string {
            $report = $this->cron->runOnce($in->bool('apply'));
            if ($report === null) {
                throw new DomainError('billing.busy', 'Another billing run is going on (or the database is being updated). Try again in a minute.');
            }
            return sprintf(
                $report['apply'] ? __('Billing ran: %1$d subscriptions looked at, %2$d actions, %3$d errors.', 'wfo-hq') : __('Dry run: %1$d subscriptions looked at, %2$d actions it would take, %3$d errors. Nothing was changed.', 'wfo-hq'),
                $report['looked_at'],
                count($report['actions']),
                count($report['errors'])
            );
        }, BillingSettingsPage::url());
    }

    public function retryEmail(): void
    {
        $email = self::posted('email_id');
        AdminAction::run('wfohq_billing_email_retry_' . $email, function () use ($email): string {
            if (!$this->outbox->retry($email)) {
                throw new DomainError('email.not_failed', 'Only a failed email can be sent again.');
            }
            return __('The email will be sent again at the next billing run.', 'wfo-hq');
        }, BillingSettingsPage::url());
    }

    public function saveSettings(): void
    {
        AdminAction::run('wfohq_billing_settings', function (Input $in): string {
            $lead = $in->int('lead_days');
            if ($lead < 0 || $lead > 60) {
                throw new DomainError('settings.lead_days', 'Issue renewal invoices between 0 and 60 days before the period ends.');
            }
            $fromEmail = $in->email('from_email');
            if ($in->text('from_email') !== '' && $fromEmail === '') {
                throw new DomainError('settings.from_email', 'The sender address is not a valid email address.');
            }
            update_option(BillingSettingsReader::AUTOMATION, $in->bool('automation') ? '1' : '0', false);
            update_option(BillingSettingsReader::CUSTOMER_EMAILS, $in->bool('customer_emails') ? '1' : '0', false);
            update_option(BillingSettingsReader::TRIAL_INVOICE, $in->bool('trial_invoice') ? '1' : '0', false);
            update_option(BillingSettingsReader::LEAD_DAYS, $lead, false);
            update_option(BillingSettingsReader::INSTRUCTIONS, mb_substr($in->textarea('instructions'), 0, 2000), false);
            update_option(BillingSettingsReader::FROM_NAME, mb_substr($in->text('from_name'), 0, 100), false);
            update_option(BillingSettingsReader::FROM_EMAIL, $fromEmail, false);
            return __('Billing settings saved.', 'wfo-hq');
        }, BillingSettingsPage::url());
    }

    private static function effectText(string $effect): string
    {
        return match ($effect) {
            'activated' => ' ' . __('The first period started.', 'wfo-hq'),
            'extended' => ' ' . __('The paid period was extended.', 'wfo-hq'),
            'restarted' => ' ' . __('A new period started today.', 'wfo-hq'),
            'wait' => ' ' . __('The first period starts once the site has checked in and the admin has access.', 'wfo-hq'),
            'review' => ' ' . __('This invoice no longer fits the paid period, so the period was not changed and the money is kept as credit for the next invoice. Check the dates.', 'wfo-hq'),
            'none_cancelled' => ' ' . __('The subscription is cancelled, so nothing else changed.', 'wfo-hq'),
            default => '',
        };
    }

    private static function activationText(string $result): string
    {
        return match ($result) {
            'activated' => ' ' . __('The first period started.', 'wfo-hq'),
            'done' => ' ' . __('The first period had already started.', 'wfo-hq'),
            'not_billing' => ' ' . __('This subscription is set by hand, so billing did not start a period.', 'wfo-hq'),
            default => '',
        };
    }

    private static function companyPage(int $company): string
    {
        return Query::page(self::COMPANY_PAGE, ['company' => $company]);
    }

    private static function posted(string $name): int
    {
        return isset($_POST[$name]) ? absint(wp_unslash($_POST[$name])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- part of the nonce action checked right after.
    }
}
