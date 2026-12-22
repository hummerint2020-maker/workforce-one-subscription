<?php

namespace WfoHq\Billing\Application;

use WfoHq\Billing\Domain\Effect;
use WfoHq\Billing\Domain\EffectRule;
use WfoHq\Billing\Domain\Invoice;
use WfoHq\Billing\Domain\InvoiceKind;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\Standing;
use WfoHq\Subscriptions\Domain\Subscription;

/**
 * Applies a paid invoice's effect to its subscription exactly once (the invoice_effects row is the proof).
 * Runs inside the caller's transaction, with the subscription and the invoice already locked.
 */
final class EffectApplier
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly InvoiceRepository $invoices,
        private readonly EffectRepository $effects,
        private readonly Audit $audit,
        private readonly Clock $clock,
    ) {
    }

    /** @return string the effect applied, or wait / review / '' (already applied) */
    public function applyOnce(Invoice $invoice, Subscription $s, bool $activationReady, int $actor): string
    {
        if ($this->effects->lockExists($invoice->id)) {
            return '';
        }
        $now = $this->clock->now();
        $state = Standing::of($s, $this->subscriptions->durations(), $now);
        $effect = EffectRule::decide($invoice, $s, $state, $now, $activationReady);
        if (!$effect->applies()) {
            return $effect->kind;
        }
        $before = self::snapshot($s);
        $cause = 'invoice ' . $invoice->number;
        if (($effect->kind === Effect::ACTIVATED || $effect->kind === Effect::RESTARTED) && $effect->start !== null && $effect->end !== null && $effect->anchor !== null
            && $effect->planVersionId !== null && $effect->cycle !== null) {
            $this->subscriptions->startPeriod($s, $effect->start, $effect->end, $effect->anchor, $effect->planVersionId, $effect->cycle, $cause);
            // The invoice shows the period it paid for (a renewal paid while suspended restarts from today).
            $this->invoices->setCovers($invoice->id, $effect->start, $effect->end, $now);
        } elseif ($effect->kind === Effect::EXTENDED && $effect->expectedEnd !== null && $effect->end !== null && $effect->planVersionId !== null && $effect->cycle !== null) {
            $this->subscriptions->extendCoverage($s, $effect->expectedEnd, $effect->end, $effect->planVersionId, $effect->cycle, $cause);
        }
        $after = $this->subscriptions->lockForBilling($s->id);
        $afterSnap = self::snapshot($after);
        $this->effects->insert($invoice->id, $s->id, $effect->kind, $before, $afterSnap, $actor, $now);
        $this->audit->record('invoice.effect_applied', 'invoice', $invoice->id, [
            'number' => $invoice->number, 'subscription_id' => $s->id, 'effect' => $effect->kind, 'before' => $before, 'after' => $afterSnap,
        ]);
        if ($effect->kind === Effect::REVIEW) {
            $this->audit->record('invoice.needs_review', 'invoice', $invoice->id, [
                'number' => $invoice->number, 'subscription_id' => $s->id, 'note' => 'paid, but it no longer fits the paid period: its money is kept as credit',
            ]);
        }
        return $effect->kind;
    }

    /**
     * @param list<int> $invoiceIds
     * @return list<int> those whose payment was set aside for review
     */
    public function reviewed(array $invoiceIds): array
    {
        return $this->effects->reviewed($invoiceIds);
    }

    /** @return array<string, mixed> */
    private static function snapshot(Subscription $s): array
    {
        return [
            'status' => $s->status->value,
            'period_start' => $s->periodStart?->format('Y-m-d H:i:s'),
            'period_end' => $s->periodEnd?->format('Y-m-d H:i:s'),
            'plan_version_id' => $s->planVersionId,
            'billing_cycle' => $s->cycle->value,
        ];
    }
}
