<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\BillingSettings;

/**
 * Billing settings from options. Automation and customer emails are off until Ahmed turns them on.
 * Grace and suspension days are the Licensing options (wfohq_grace_days, wfohq_suspend_days).
 */
final class BillingSettingsReader implements BillingSettings
{
    public const AUTOMATION = 'wfohq_billing_automation';
    public const CUSTOMER_EMAILS = 'wfohq_billing_customer_emails';
    public const TRIAL_INVOICE = 'wfohq_billing_trial_invoice';
    public const LEAD_DAYS = 'wfohq_renewal_lead_days';
    public const INSTRUCTIONS = 'wfohq_payment_instructions';
    public const FROM_NAME = 'wfohq_billing_from_name';
    public const FROM_EMAIL = 'wfohq_billing_from_email';
    public const LAST_TICK = 'wfohq_billing_tick_last';

    public function automationOn(): bool
    {
        return get_option(self::AUTOMATION, '0') === '1';
    }

    public function customerEmailsOn(): bool
    {
        return get_option(self::CUSTOMER_EMAILS, '0') === '1';
    }

    public function trialInvoiceOn(): bool
    {
        return get_option(self::TRIAL_INVOICE, '1') === '1';
    }

    public function renewalLeadDays(): int
    {
        $value = get_option(self::LEAD_DAYS, 7);
        return is_numeric($value) ? max(0, min(60, (int) $value)) : 7;
    }

    public function initialDueDays(): int
    {
        return 7;
    }

    public function paymentInstructions(): string
    {
        $value = get_option(self::INSTRUCTIONS, '');
        return is_string($value) ? $value : '';
    }

    public static function fromName(): string
    {
        $value = get_option(self::FROM_NAME, '');
        return is_string($value) && trim($value) !== '' ? $value : 'Workforce One';
    }

    public static function fromEmail(): string
    {
        $value = get_option(self::FROM_EMAIL, '');
        return is_string($value) && is_email($value) ? $value : '';
    }
}
