<?php

namespace WfoHq\Licensing\Domain;

/**
 * The mode HQ signs now and, when known, the next one and when it starts.
 * stale: a next step was due but its date has passed or is missing (statuses move by hand until billing),
 * so HQ announces none rather than letting the site lock itself while HQ still says full.
 * status: the status word to sign when it differs from the stored one (billing rows, worked out from coverage).
 */
final class LicenceState
{
    public function __construct(
        public readonly Mode $mode,
        public readonly ?Mode $nextMode,
        public readonly ?\DateTimeImmutable $nextAt,
        public readonly bool $stale = false,
        public readonly ?string $status = null,
    ) {
    }
}
