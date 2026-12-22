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

    public function due(int $limit, int $maxAttempts): array
    {
        return $this->db->rows(
            "SELECT id, recipient, subject, body FROM %i WHERE status = 'queued' OR (status = 'failed' AND attempts < %d) ORDER BY id LIMIT %d",
            $this->db->table('billing_emails'),
            $maxAttempts,
            $limit
        );
    }

    public function claim(int $id): bool
    {
        return $this->db->exec("UPDATE %i SET status = 'sending', attempts = attempts + 1 WHERE id = %d AND status IN ('queued', 'failed')", $this->db->table('billing_emails'), $id) === 1;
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
        return $this->db->exec("UPDATE %i SET status = 'queued', attempts = 0 WHERE id = %d AND status = 'failed'", $this->db->table('billing_emails'), $id) === 1;
    }

    public function recent(int $limit): array
    {
        return $this->db->rows('SELECT id, kind, recipient, subject, body, status, attempts, last_error, created_at, sent_at FROM %i ORDER BY id DESC LIMIT %d', $this->db->table('billing_emails'), $limit);
    }

    public function failedCount(): int
    {
        return (int) $this->db->var("SELECT COUNT(*) FROM %i WHERE status = 'failed' AND attempts >= 3", $this->db->table('billing_emails'));
    }
}
