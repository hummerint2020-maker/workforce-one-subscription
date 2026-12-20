<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\SigningKeyRepository;
use WfoHq\Licensing\Domain\SigningKey;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Errors\StorageError;

final class WpdbSigningKeyRepository implements SigningKeyRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    public function find(string $kid): ?SigningKey
    {
        $row = $this->db->row('SELECT * FROM %i WHERE kid = %s', $this->db->table('signing_keys'), $kid);
        return $row === null ? null : self::key($row);
    }

    public function all(): array
    {
        return array_map([self::class, 'key'], $this->db->rows('SELECT * FROM %i ORDER BY created_at, kid', $this->db->table('signing_keys')));
    }

    public function insert(string $kid, string $publicKey, \DateTimeImmutable $now): void
    {
        try {
            $this->db->insert($this->db->table('signing_keys'), ['kid' => $kid, 'public_key' => $publicKey, 'created_at' => Dates::toDb($now)], ['%s', '%s', '%s']);
        } catch (StorageError $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new DomainError('signing_key.exists', 'That key id or public key is already registered.');
            }
            throw $e;
        }
    }

    public function retire(string $kid, \DateTimeImmutable $now): void
    {
        $this->db->exec('UPDATE %i SET retired_at = %s WHERE kid = %s AND retired_at IS NULL', $this->db->table('signing_keys'), Dates::toDb($now), $kid);
    }

    /** @param array<string, string|null> $row */
    private static function key(array $row): SigningKey
    {
        return new SigningKey((string) $row['kid'], (string) $row['public_key'], Dates::required($row['created_at']), Dates::fromDb($row['retired_at']));
    }
}
