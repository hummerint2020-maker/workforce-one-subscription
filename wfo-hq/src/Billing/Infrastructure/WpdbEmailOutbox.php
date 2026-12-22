<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\EmailOutboxRepository;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;

final class WpdbEmailOutbox implements EmailOutboxRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    public function insert(array $row): bool
    {
        return $this->db->insertUnlessDuplicate($this->db->table('billing_emails'), $row) !== null;
    }

    public function due(int $limit, int $maxAttempts, \DateTimeImmutable $staleBefore): array
    {
        return $this->db->rows(
            "SELECT id, recipient, subject, body, to_customer FROM %i
            WHERE status = 'queued' OR (status = 'failed' AND attempts < %d) OR (status = 'sending' AND claimed_at < %s AND attempts < %d)
            ORDER BY id LIMIT %d",
            $this->db->table('billing_emails'),
            $maxAttempts,
            Dates::toDb($staleBefore),
            $maxAttempts,
            $limit
        );
    }

    public function claim(int $id, \DateTimeImmutable $at): bool
    {
        $stale = Dates::toDb($at->modify('-30 minutes'));
        return $this->db->exec(
            "UPDATE %i SET status = 'sending', attempts = attempts + 1, claimed_at = %s WHERE id = %d AND (status IN ('queued', 'failed') OR (status = 'sending' AND claimed_at < %s))",
            $this->db->table('billing_emails'),
            Dates::toDb($at),
            $id,
            $stale
        ) === 1;
    }

    public function suppress(int $id): void
    {
        $this->db->exec("UPDATE %i SET status = 'suppressed' WHERE id = %d AND status IN ('queued', 'failed')", $this->db->table('billing_emails'), $id);
    }

    public function markSent(int $id, \DateTimeImmutable $at): void
    {
        $this->db->exec("UPDATE %i SET status = 'sent', sent_at = %s, last_error = '' WHERE id = %d", $this->db->table('billing_emails'), Dates::toDb($at), $id);
    }

    public function markFailed(int $id, string $error): void
    {
        $this->db->exec("UPDATE %i SET status = 'failed', last_error = %s WHERE id = %d", $this->db->table('billing_emails'), mb_substr($error, 0, 255), $id);
    }

    public function retry(int $id): bool
    {
        return $this->db->exec(
            "UPDATE %i SET status = 'queued', attempts = 0 WHERE id = %d AND (status = 'failed' OR (status = 'sending' AND claimed_at < UTC_TIMESTAMP() - INTERVAL 30 MINUTE))",
            $this->db->table('billing_emails'),
            $id
        ) === 1;
    }

    public function recent(int $limit): array
    {
        return $this->db->rows('SELECT id, kind, recipient, subject, body, status, attempts, last_error, created_at, sent_at FROM %i ORDER BY id DESC LIMIT %d', $this->db->table('billing_emails'), $limit);
    }

    public function purge(\DateTimeImmutable $before): int
    {
        return $this->db->exec("DELETE FROM %i WHERE created_at < %s AND status IN ('sent', 'suppressed') LIMIT 5000", $this->db->table('billing_emails'), Dates::toDb($before));
    }

    public function failedCount(): int
    {
        // Out of tries, or a send that never finished.
        return (int) $this->db->var(
            "SELECT COUNT(*) FROM %i WHERE (status = 'failed' AND attempts >= 3) OR (status = 'sending' AND claimed_at < UTC_TIMESTAMP() - INTERVAL 30 MINUTE)",
            $this->db->table('billing_emails')
        );
    }
}
