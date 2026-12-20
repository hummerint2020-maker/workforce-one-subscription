<?php

namespace WfoHq\Platform\RateLimit;

use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Db;

final class WpdbRateLimiter implements RateLimiter
{
    public function __construct(private readonly Db $db, private readonly Clock $clock)
    {
    }

    public function hit(string $bucket, int $windowSeconds): int
    {
        $bucket = self::bucket($bucket);
        $start = $this->windowStart($windowSeconds);
        // One statement: two requests in the same window never lose a hit.
        $this->db->exec(
            'INSERT INTO %i (bucket, window_start, hits) VALUES (%s, %d, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
            $this->db->table('rate_hits'),
            $bucket,
            $start
        );
        return (int) $this->db->var('SELECT hits FROM %i WHERE bucket = %s AND window_start = %d', $this->db->table('rate_hits'), $bucket, $start);
    }

    public function count(string $bucket, int $windowSeconds): int
    {
        return (int) $this->db->var(
            'SELECT hits FROM %i WHERE bucket = %s AND window_start = %d',
            $this->db->table('rate_hits'),
            self::bucket($bucket),
            $this->windowStart($windowSeconds)
        );
    }

    public function purge(\DateTimeImmutable $before, int $limit): int
    {
        return $this->db->exec('DELETE FROM %i WHERE window_start < %d LIMIT %d', $this->db->table('rate_hits'), $before->getTimestamp(), $limit);
    }

    private function windowStart(int $windowSeconds): int
    {
        $now = $this->clock->now()->getTimestamp();
        return $now - ($now % max(1, $windowSeconds));
    }

    private static function bucket(string $bucket): string
    {
        if (!preg_match('/^[a-z0-9_:.-]{1,64}$/', $bucket)) {
            throw new \InvalidArgumentException('Bad rate-limit bucket.');
        }
        return $bucket;
    }
}
