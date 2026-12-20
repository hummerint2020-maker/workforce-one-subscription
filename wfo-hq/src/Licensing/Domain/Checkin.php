<?php

namespace WfoHq\Licensing\Domain;

/**
 * One successful check: what the site reported and the mode HQ signed.
 */
final class Checkin
{
    public function __construct(
        public readonly \DateTimeImmutable $at,
        public readonly string $ip,
        public readonly string $pluginVersion,
        public readonly int $employees,
        public readonly int $dailyWorkers,
        public readonly string $modeApplied,
        public readonly string $modeSent,
    ) {
    }
}
