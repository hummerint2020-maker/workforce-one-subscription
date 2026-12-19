<?php

namespace WfoHq\Platform\Clock;

/**
 * A clock that says what the test tells it to.
 */
final class FrozenClock implements Clock
{
    private \DateTimeImmutable $now;

    public function __construct(string $utc = '2027-01-01 00:00:00')
    {
        $this->now = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function set(string $utc): void
    {
        $this->now = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }
}
