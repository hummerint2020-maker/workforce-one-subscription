<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;
use WfoHq\Provisioning\Application\JobRepository;
use WfoHq\Provisioning\Domain\Job;
use WfoHq\Provisioning\Domain\JobStatus;
use WfoHq\Provisioning\Domain\JobType;

final class WpdbJobRepository implements JobRepository
{
    private const COLUMNS = 'id, company_id, type, status, server_code, payload, agent_id, claim_token_hash, claim_request_id, trace_id, claimed_at,
        claim_expires_at, started_at, stage, licence_prefix, attempts, result_code, failed_step, site_url, result_hash, finished_at, review_reason,
        reviewed_at, retry_of, created_at, updated_at';

    /** Columns update() may change. */
    private const WRITABLE = ['status', 'open_slot', 'agent_id', 'claim_token_hash', 'claim_request_id', 'trace_id', 'claimed_at', 'claim_expires_at',
        'started_at', 'stage', 'licence_prefix', 'licence_delivered_at', 'licence_revoked_at', 'attempts', 'result_code', 'failed_step', 'site_url',
        'result_hash', 'result_at', 'finished_at', 'review_reason', 'reviewed_at', 'reviewed_by'];

    public function __construct(private readonly Db $db)
    {
    }

    public function insert(array $row): ?int
    {
        return $this->db->insertUnlessDuplicate($this->db->table('provisioning_jobs'), $row);
    }

    public function find(int $id, bool $forUpdate = false): ?Job
    {
        $row = $this->db->row('SELECT ' . self::COLUMNS . ' FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('provisioning_jobs'), $id);
        return $row === null ? null : self::job($row);
    }

    public function update(int $id, array $fields, \DateTimeImmutable $now): void
    {
        $set = [];
        $args = [$this->db->table('provisioning_jobs')];
        foreach ($fields as $column => $value) {
            if (!in_array($column, self::WRITABLE, true)) {
                throw new \InvalidArgumentException('Not a writable job column: ' . $column);
            }
            if ($value === null) {
                $set[] = "`{$column}` = NULL";
            } elseif (is_int($value)) {
                $set[] = "`{$column}` = %d";
                $args[] = $value;
            } else {
                $set[] = "`{$column}` = %s";
                $args[] = (string) $value;
            }
        }
        $set[] = 'updated_at = %s';
        $args[] = Dates::toDb($now);
        $args[] = $id;
        $this->db->exec('UPDATE %i SET ' . implode(', ', $set) . ' WHERE id = %d', ...$args);
    }

    public function oldestQueued(array $types, string $serverCode): ?Job
    {
        $types = array_values(array_intersect($types, [JobType::Create->value, JobType::ResendInvite->value]));
        if ($types === []) {
            return null;
        }
        $in = implode(',', array_fill(0, count($types), '%s'));
        $server = $serverCode === '' ? '' : ' AND (server_code = \'\' OR server_code = %s)';
        $args = array_merge([$this->db->table('provisioning_jobs')], $types, $serverCode === '' ? [] : [$serverCode]);
        $row = $this->db->row('SELECT ' . self::COLUMNS . " FROM %i WHERE status = 'queued' AND type IN ({$in}){$server} ORDER BY id LIMIT 1", ...$args);
        return $row === null ? null : self::job($row);
    }

    public function expiredClaims(\DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->db->rows(
            "SELECT id FROM %i WHERE status IN ('claimed', 'running') AND claim_expires_at < %s ORDER BY claim_expires_at LIMIT %d",
            $this->db->table('provisioning_jobs'),
            Dates::toDb($now),
            $limit
        );
        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    public function forCompany(int $companyId, int $limit = 20): array
    {
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . ' FROM %i WHERE company_id = %d ORDER BY id DESC LIMIT %d', $this->db->table('provisioning_jobs'), $companyId, $limit);
        return array_map([self::class, 'job'], $rows);
    }

    public function page(string $status, int $page, int $perPage): array
    {
        $table = $this->db->table('provisioning_jobs');
        $valid = JobStatus::tryFrom($status) !== null;
        $where = $valid ? 'status = %s' : '1 = 1';
        $args = $valid ? [$status] : [];
        $total = (int) $this->db->var("SELECT COUNT(*) FROM %i WHERE {$where}", $table, ...$args);
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . " FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $table, ...$args, ...[$perPage, ($page - 1) * $perPage]);
        return ['rows' => array_map([self::class, 'job'], $rows), 'total' => $total];
    }

    public function review(\DateTimeImmutable $queuedBefore, int $limit = 100): array
    {
        $rows = $this->db->rows(
            'SELECT ' . self::COLUMNS . " FROM %i WHERE (status IN ('needs_review', 'failed') AND reviewed_at IS NULL) OR (status = 'queued' AND created_at < %s) ORDER BY id DESC LIMIT %d",
            $this->db->table('provisioning_jobs'),
            Dates::toDb($queuedBefore),
            $limit
        );
        return array_map([self::class, 'job'], $rows);
    }

    public function unreviewed(int $companyId, string $type): ?int
    {
        $id = $this->db->var("SELECT id FROM %i WHERE company_id = %d AND type = %s AND status IN ('needs_review', 'failed') AND reviewed_at IS NULL ORDER BY id DESC LIMIT 1", $this->db->table('provisioning_jobs'), $companyId, $type);
        return $id !== null ? (int) $id : null;
    }

    public function openFor(int $companyId, string $type): ?int
    {
        $id = $this->db->var('SELECT id FROM %i WHERE open_slot = %s', $this->db->table('provisioning_jobs'), ($type === 'create' ? 'create:' : 'invite:') . $companyId);
        return $id !== null ? (int) $id : null;
    }

    public function heldBy(int $agentId): int
    {
        return (int) $this->db->var("SELECT COUNT(*) FROM %i WHERE agent_id = %d AND status IN ('claimed', 'running')", $this->db->table('provisioning_jobs'), $agentId);
    }

    public function exists(int $companyId, string $type, string $status): bool
    {
        return $this->db->var('SELECT id FROM %i WHERE company_id = %d AND type = %s AND status = %s LIMIT 1', $this->db->table('provisioning_jobs'), $companyId, $type, $status) !== null;
    }

    public function everFor(int $companyId, string $type): bool
    {
        return $this->db->var('SELECT id FROM %i WHERE company_id = %d AND type = %s LIMIT 1', $this->db->table('provisioning_jobs'), $companyId, $type) !== null;
    }

    /** @param array<string, string|null> $row */
    private static function job(array $row): Job
    {
        $payload = json_decode((string) $row['payload'], true);
        $strings = [];
        foreach (is_array($payload) ? $payload : [] as $key => $value) {
            if (is_string($value)) {
                $strings[(string) $key] = $value;
            }
        }
        return new Job(
            (int) $row['id'],
            (int) $row['company_id'],
            JobType::from((string) $row['type']),
            JobStatus::from((string) $row['status']),
            (string) $row['server_code'],
            $strings,
            $row['agent_id'] !== null ? (int) $row['agent_id'] : null,
            (string) $row['claim_token_hash'],
            (string) $row['claim_request_id'],
            (string) $row['trace_id'],
            Dates::fromDb($row['claimed_at']),
            Dates::fromDb($row['claim_expires_at']),
            Dates::fromDb($row['started_at']),
            (string) $row['stage'],
            (string) $row['licence_prefix'],
            (int) $row['attempts'],
            (string) $row['result_code'],
            (string) $row['failed_step'],
            (string) $row['site_url'],
            (string) $row['result_hash'],
            Dates::fromDb($row['finished_at']),
            (string) $row['review_reason'],
            Dates::fromDb($row['reviewed_at']),
            $row['retry_of'] !== null ? (int) $row['retry_of'] : null,
            Dates::required($row['created_at']),
            Dates::required($row['updated_at'])
        );
    }
}
