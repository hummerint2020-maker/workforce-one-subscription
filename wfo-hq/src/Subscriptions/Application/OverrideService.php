<?php

namespace WfoHq\Subscriptions\Application;

use WfoHq\Plans\Domain\EntitlementCatalog;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\RequestContext;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Support\Reason;
use WfoHq\Subscriptions\Domain\Override;

/**
 * Temporary exceptions to a company's plan. One active override per key: a new one ends the old one.
 */
final class OverrideService
{
    public function __construct(
        private readonly OverrideRepository $overrides,
        private readonly SubscriptionRepository $subscriptions,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly RequestContext $context,
    ) {
    }

    public function add(int $companyId, string $key, string $value, ?\DateTimeImmutable $expiresAt, string $reason): int
    {
        $value = EntitlementCatalog::normalize($key, $value);
        $reason = Reason::check($reason);
        $now = $this->clock->now();
        if ($expiresAt === null || $expiresAt <= $now) {
            throw new DomainError('override.expiry_in_past', 'Pick when the exception ends; it must be in the future.');
        }
        return $this->transaction->run(function () use ($companyId, $key, $value, $expiresAt, $reason, $now): int {
            // The live subscription's row lock keeps two override changes for one company from crossing.
            if ($this->subscriptions->liveForCompany($companyId, true) === null) {
                throw new DomainError('override.no_subscription', 'This company has no live subscription.');
            }
            $actor = $this->context->actorUserId();
            foreach ($this->overrides->activeFor($companyId, $now) as $old) {
                if ($old->key === $key && $this->overrides->markEnded($old->id, $actor, $now) === 1) {
                    // Only when this request ended it: an end() that committed first already wrote its own entry.
                    $this->audit->record('override.ended', 'override', $old->id, ['company_id' => $companyId, 'entitlement' => $key, 'reason' => 'replaced by a new exception']);
                }
            }
            $id = $this->overrides->insert($companyId, $key, $value, $reason, $expiresAt, $actor, $now);
            $this->audit->record('override.added', 'override', $id, [
                'company_id' => $companyId, 'entitlement' => $key, 'value' => $value, 'expires_at' => $expiresAt->format('Y-m-d H:i:s'), 'reason' => $reason,
            ]);
            return $id;
        });
    }

    public function end(int $id, string $reason): void
    {
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($id, $reason): void {
            $override = $this->overrides->find($id, true);
            if ($override === null) {
                throw new DomainError('override.not_found', 'That exception does not exist.');
            }
            $now = $this->clock->now();
            if (!$override->isActiveAt($now)) {
                throw new DomainError('override.already_ended', 'This exception has already ended.');
            }
            if ($this->overrides->markEnded($id, $this->context->actorUserId(), $now) !== 1) {
                throw new DomainError('override.already_ended', 'This exception has already ended.');
            }
            $this->audit->record('override.ended', 'override', $id, ['company_id' => $override->companyId, 'entitlement' => $override->key, 'reason' => $reason]);
        });
    }

    /** @return list<Override> */
    public function recentFor(int $companyId, int $limit = 20): array
    {
        return $this->overrides->recentFor($companyId, $limit);
    }
}
