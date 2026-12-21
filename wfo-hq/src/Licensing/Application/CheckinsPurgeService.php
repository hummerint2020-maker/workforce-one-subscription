<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\RateLimit\RateLimiter;

/**
 * Daily: checkins older than 90 days and rate-limit windows older than a day, in small batches.
 */
final class CheckinsPurgeService
{
    public const KEEP_DAYS = 90;
    public const BATCH = 1000;
    public const MAX_BATCHES = 50;

    public function __construct(
        private readonly LicenceRepository $licences,
        private readonly RateLimiter $rateLimiter,
        private readonly Clock $clock,
    ) {
    }

    /** @return array{checkins: int, rate_hits: int} rows deleted */
    public function purge(): array
    {
        $now = $this->clock->now();
        $deleted = ['checkins' => 0, 'rate_hits' => 0];
        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $n = $this->licences->purgeCheckins($now->modify('-' . self::KEEP_DAYS . ' days'), self::BATCH);
            $deleted['checkins'] += $n;
            if ($n < self::BATCH) {
                break;
            }
        }
        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $n = $this->rateLimiter->purge($now->modify('-1 day'), self::BATCH);
            $deleted['rate_hits'] += $n;
            if ($n < self::BATCH) {
                break;
            }
        }
        return $deleted;
    }
}
