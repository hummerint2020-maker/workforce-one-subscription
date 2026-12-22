<?php

namespace WfoHq\Billing\Domain;

use WfoHq\Subscriptions\Domain\BillingCycle;

/**
 * What a paid invoice does to its subscription (EffectRule). kind:
 *  activated / restarted: a period from $start to $end; extended: period_end moves from $expectedEnd to $end;
 *  none_cancelled: money kept, coverage untouched; wait: not yet (the first period waits for setup);
 *  review: coverage untouched (the invoice no longer fits the subscription); the effect row marks it, so its money
 *  counts as credit for the next invoice, and Ahmed is told.
 */
final class Effect
{
    public const ACTIVATED = 'activated';
    public const EXTENDED = 'extended';
    public const RESTARTED = 'restarted';
    public const NONE_CANCELLED = 'none_cancelled';
    public const WAIT = 'wait';
    public const REVIEW = 'review';

    public function __construct(
        public readonly string $kind,
        public readonly ?\DateTimeImmutable $start = null,
        public readonly ?\DateTimeImmutable $end = null,
        public readonly ?int $anchor = null,
        public readonly ?\DateTimeImmutable $expectedEnd = null,
        public readonly ?int $planVersionId = null,
        public readonly ?BillingCycle $cycle = null,
    ) {
    }

    /** Whether it is final and gets an effect row (wait is not: it is decided again later). */
    public function applies(): bool
    {
        return in_array($this->kind, [self::ACTIVATED, self::EXTENDED, self::RESTARTED, self::NONE_CANCELLED, self::REVIEW], true);
    }
}
