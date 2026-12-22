<?php

namespace WfoHq\Provisioning\Infrastructure;

use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;
use WfoHq\Provisioning\Application\AgentTokenRepository;
use WfoHq\Provisioning\Domain\AgentToken;

final class WpdbAgentTokenRepository implements AgentTokenRepository
{
    private const COLUMNS = 'id, name, token_prefix, server_code, allowed_ip, base_domain, created_at, last_used_at, last_ip, last_agent_version, revoked_at';

    public function __construct(private readonly Db $db)
    {
    }

    public function insert(array $row): int
    {
        $id = $this->db->insertUnlessDuplicate($this->db->table('agent_tokens'), $row);
        if ($id === null) {
            throw new \RuntimeException('An agent token with the same hash already exists.');
        }
        return $id;
    }

    public function findByHash(string $hash): ?AgentToken
    {
        $row = $this->db->row('SELECT ' . self::COLUMNS . ' FROM %i WHERE token_hash = %s', $this->db->table('agent_tokens'), $hash);
        return $row === null ? null : self::token($row);
    }

    public function find(int $id, bool $forUpdate = false): ?AgentToken
    {
        $row = $this->db->row('SELECT ' . self::COLUMNS . ' FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('agent_tokens'), $id);
        return $row === null ? null : self::token($row);
    }

    public function all(): array
    {
        return array_map([self::class, 'token'], $this->db->rows('SELECT ' . self::COLUMNS . ' FROM %i ORDER BY id DESC LIMIT 100', $this->db->table('agent_tokens')));
    }

    public function revoke(int $id, int $by, string $reason, \DateTimeImmutable $at): void
    {
        $this->db->exec('UPDATE %i SET revoked_at = %s, revoked_by = %d, revoke_reason = %s WHERE id = %d AND revoked_at IS NULL', $this->db->table('agent_tokens'), Dates::toDb($at), $by, $reason, $id);
    }

    public function touch(int $id, string $ip, string $version, \DateTimeImmutable $at): void
    {
        $this->db->exec('UPDATE %i SET last_used_at = %s, last_ip = %s, last_agent_version = %s WHERE id = %d', $this->db->table('agent_tokens'), Dates::toDb($at), mb_substr($ip, 0, 45), mb_substr($version, 0, 20), $id);
    }

    /** @param array<string, string|null> $row */
    private static function token(array $row): AgentToken
    {
        return new AgentToken(
            (int) $row['id'],
            (string) $row['name'],
            (string) $row['token_prefix'],
            (string) $row['server_code'],
            (string) $row['allowed_ip'],
            (string) $row['base_domain'],
            Dates::required($row['created_at']),
            Dates::fromDb($row['last_used_at']),
            (string) $row['last_ip'],
            (string) $row['last_agent_version'],
            Dates::fromDb($row['revoked_at'])
        );
    }
}
