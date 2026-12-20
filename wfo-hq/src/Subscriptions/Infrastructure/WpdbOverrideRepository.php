<?php

namespace WfoHq\Subscriptions\Infrastructure;

use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;
use WfoHq\Subscriptions\Application\OverrideRepository;
use WfoHq\Subscriptions\Domain\Override;

final class WpdbOverrideRepository implements OverrideRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    public function insert(int $companyId, string $key, string $value, string $reason, \DateTimeImmutable $expiresAt, int $createdBy, \DateTimeImmutable $now): int
    {
        return $this->db->insert($this->db->table('company_overrides'), [
            'company_id' => $companyId, 'ent_key' => $key, 'ent_value' => $value, 'reason' => $reason,
            'expires_at' => Dates::toDb($expiresAt), 'created_by' => $createdBy, 'created_at' => Dates::toDb($now),
        ], ['%d', '%s', '%s', '%s', '%s', '%d', '%s']);
    }

    public function find(int $id, bool $forUpdate = false): ?Override
    {
        $row = $this->db->row('SELECT * FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('company_overrides'), $id);
        return $row === null ? null : self::override($row);
    }

    public function activeFor(int $companyId, \DateTimeImmutable $now): array
    {
        $rows = $this->db->rows(
            'SELECT * FROM %i WHERE company_id = %d AND ended_at IS NULL AND expires_at > %s ORDER BY created_at, id',
            $this->db->table('company_overrides'),
            $companyId,
            Dates::toDb($now)
        );
        return array_map([self::class, 'override'], $rows);
    }

    public function recentFor(int $companyId, int $limit): array
    {
        $rows = $this->db->rows(
            'SELECT * FROM %i WHERE company_id = %d ORDER BY created_at DESC, id DESC LIMIT %d',
            $this->db->table('company_overrides'),
            $companyId,
            max(1, min(200, $limit))
        );
        return array_map([self::class, 'override'], $rows);
    }

    public function markEnded(int $id, int $endedBy, \DateTimeImmutable $now): int
    {
        return $this->db->exec('UPDATE %i SET ended_at = %s, ended_by = %d WHERE id = %d AND ended_at IS NULL', $this->db->table('company_overrides'), Dates::toDb($now), $endedBy, $id);
    }

    /** @param array<string, string|null> $row */
    private static function override(array $row): Override
    {
        return new Override(
            (int) $row['id'],
            (int) $row['company_id'],
            (string) $row['ent_key'],
            (string) $row['ent_value'],
            (string) $row['reason'],
            Dates::required($row['expires_at']),
            Dates::fromDb($row['ended_at']),
            Dates::required($row['created_at'])
        );
    }
}
