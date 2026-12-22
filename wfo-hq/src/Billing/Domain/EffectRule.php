<?php

namespace WfoHq\Billing\Domain;

use WfoHq\Subscriptions\Domain\BillingPeriod;
use WfoHq\Subscriptions\Domain\BillingState;
use WfoHq\Subscriptions\Domain\Subscription;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

/**
 * Decides what a paid invoice does (docs/tasks/phase-6-invoices.md §2). Pure: it returns the change, the service makes it.
 */
final class EffectRule
{
    public static function decide(Invoice $invoice, Subscription $s, BillingState $state, \DateTimeImmutable $now, bool $activationReady): Effect
    {
        if ($s->status === SubscriptionStatus::Cancelled) {
            return new Effect(Effect::NONE_CANCELLED);
        }
        if ($invoice->kind === InvoiceKind::Renewal) {
            if ($state === BillingState::Suspended) {
                return self::fresh(Effect::RESTARTED, $invoice, $now); // a new period from the payment day
            }
            if ($s->periodEnd === null || $invoice->coversStart === null || $invoice->coversEnd === null
                || $s->periodEnd->getTimestamp() !== $invoice->coversStart->getTimestamp()) {
                return new Effect(Effect::REVIEW); // coverage moved since this invoice was issued: never extend twice
            }
            return new Effect(Effect::EXTENDED, $invoice->coversStart, $invoice->coversEnd, null, $s->periodEnd, $invoice->planVersionId, $invoice->cycle);
        }
        // Initial invoice.
        if ($state === BillingState::PendingSetup) {
            return $activationReady ? self::fresh(Effect::ACTIVATED, $invoice, $now) : new Effect(Effect::WAIT);
        }
        if ($state === BillingState::Trial && $s->trialEndsAt !== null && $s->trialEndsAt > $now) {
            return self::fresh(Effect::RESTARTED, $invoice, $s->trialEndsAt); // paid during the trial: the period starts when it ends
        }
        if ($s->periodEnd !== null) {
            return new Effect(Effect::REVIEW); // already has paid coverage: this first invoice is not needed any more
        }
        return self::fresh($s->activatedAt === null ? Effect::ACTIVATED : Effect::RESTARTED, $invoice, $now);
    }

    private static function fresh(string $kind, Invoice $invoice, \DateTimeImmutable $from): Effect
    {
        $period = BillingPeriod::first($from, $invoice->cycle);
        return new Effect($kind, $period['start'], $period['end'], $period['anchor'], null, $invoice->planVersionId, $invoice->cycle);
    }
}
