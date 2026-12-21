<?php

namespace WfoHq\Platform\RateLimit;

/**
 * Fixed-window counters. A bucket names what is counted (e.g. "ip:<hash>"); the caller hashes anything personal.
 */
interface RateLimiter
{
    /** Counts one hit and returns the hits in the current window, this one included. */
    public function hit(string $bucket, int $windowSeconds): int;

    /** The hits in the current window, without counting one. */
    public function count(string $bucket, int $windowSeconds): int;

    /** Deletes windows that started before $before; returns rows deleted (at most $limit). */
    public function purge(\DateTimeImmutable $before, int $limit): int;
}
