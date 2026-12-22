<?php

namespace WfoHq\Billing\Application;

interface BillingSettings
{
    /** Renewal invoices, standing changes and reminders run by themselves (off: the hourly tick only reports). */
    public function automationOn(): bool;

    /** Emails to customers go out (off: they are kept as "suppressed"). */
    public function customerEmailsOn(): bool;

    /** The first invoice of a trial is issued this many days before it ends (automation on). */
    public function trialInvoiceOn(): bool;

    public function renewalLeadDays(): int;

    /** Days from issue to due for an initial invoice. */
    public function initialDueDays(): int;

    /** The text that tells customers how to pay (bank, InstaPay); empty until Ahmed writes it. */
    public function paymentInstructions(): string;
}
