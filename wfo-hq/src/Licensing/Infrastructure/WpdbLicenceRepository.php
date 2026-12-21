<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\LicenceRepository;
use WfoHq\Licensing\Domain\Checkin;
use WfoHq\Licensing\Domain\Licence;
use WfoHq\Licensing\Domain\LicenceStatus;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Errors\StorageError;

final class WpdbLicenceRepository implements LicenceRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    public function forCompany(int $companyId, bool $forUpdate = false): ?Licence
    {
        $row = $this->db->row('SELECT * FROM %i WHERE company_id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('licences'), $companyId);
        return $row === null ? null : self::licence($row);
    }

    public function activeByHash(string $hash): ?Licence
    {
        $row = $this->db->row('SELECT * FROM %i WHERE key_hash = %s AND status = %s', $this->db->table('licences'), $hash, LicenceStatus::Active->value);
        return $row === null ? null : self::licence($row);
    }

    public function lockActive(int $id, string $hash): bool
    {
        return $this->db->var('SELECT id FROM %i WHERE id = %d AND key_hash = %s AND status = %s FOR UPDATE', $this->db->table('licences'), $id, $hash, LicenceStatus::Active->value) !== null;
    }

    public function insert(int $companyId, string $hash, string $prefix, \DateTimeImmutable $now): int
    {
        try {
            return $this->db->insert($this->db->table('licences'), [
                'company_id' => $companyId, 'key_hash' => $hash, 'key_prefix' => $prefix, 'status' => LicenceStatus::Active->value,
                'issued_at' => Dates::toDb($now), 'created_at' => Dates::toDb($now), 'updated_at' => Dates::toDb($now),
            ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s']);
        } catch (StorageError $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new DomainError('licence.exists', 'This company already has a licence key.');
            }
            throw $e;
        }
    }

    public function replaceKey(int $id, string $hash, string $prefix, \DateTimeImmutable $now): void
    {
        $this->db->exec(
            'UPDATE %i SET key_hash = %s, key_prefix = %s, status = %s, rotated_at = %s, revoked_at = NULL, updated_at = %s WHERE id = %d',
            $this->db->table('licences'),
            $hash,
            $prefix,
            LicenceStatus::Active->value,
            Dates::toDb($now),
            Dates::toDb($now),
            $id
        );
    }

    public function revoke(int $id, \DateTimeImmutable $now): void
    {
        $this->db->exec(
            'UPDATE %i SET status = %s, revoked_at = %s, updated_at = %s WHERE id = %d',
            $this->db->table('licences'),
            LicenceStatus::Revoked->value,
            Dates::toDb($now),
            Dates::toDb($now),
            $id
        );
    }

    public function bindSite(int $id, string $host, \DateTimeImmutable $now): bool
    {
        // Only while unbound: of two first checks at once, one binds and the other compares against it.
        return $this->db->exec("UPDATE %i SET site_host = %s, updated_at = %s WHERE id = %d AND site_host = ''", $this->db->table('licences'), $host, Dates::toDb($now), $id) === 1;
    }

    public function resetSite(int $id, \DateTimeImmutable $now): void
    {
        $this->db->exec("UPDATE %i SET site_host = '', refused_host = '', refused_at = NULL, updated_at = %s WHERE id = %d", $this->db->table('licences'), Dates::toDb($now), $id);
    }

    public function noteRefusedSite(int $id, string $host, \DateTimeImmutable $now): void
    {
        $this->db->exec('UPDATE %i SET refused_host = %s, refused_at = %s WHERE id = %d', $this->db->table('licences'), $host, Dates::toDb($now), $id);
    }

    public function recordCheck(int $id, Checkin $checkin): void
    {
        $at = Dates::toDb($checkin->at);
        $this->db->insert($this->db->table('checkins'), [
            'licence_id' => $id, 'at' => $at, 'ip' => $checkin->ip, 'plugin_version' => $checkin->pluginVersion, 'employees' => $checkin->employees,
            'daily_workers' => $checkin->dailyWorkers, 'mode_applied' => $checkin->modeApplied, 'mode_sent' => $checkin->modeSent,
        ], ['%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s']);
        // One statement, last writer wins; last_mode_applied_at moves only when the reported mode changes.
        $this->db->exec(
            'UPDATE %i SET last_mode_applied_at = IF(last_mode_applied = %s, last_mode_applied_at, %s), last_check_at = %s, last_ip = %s, last_plugin_version = %s,
                last_employees = %d, last_daily_workers = %d, last_mode_applied = %s, last_mode_sent = %s WHERE id = %d',
            $this->db->table('licences'),
            $checkin->modeApplied,
            $at,
            $at,
            $checkin->ip,
            $checkin->pluginVersion,
            $checkin->employees,
            $checkin->dailyWorkers,
            $checkin->modeApplied,
            $checkin->modeSent,
            $id
        );
    }

    public function recentCheckins(int $id, int $limit): array
    {
        $rows = $this->db->rows('SELECT * FROM %i WHERE licence_id = %d ORDER BY id DESC LIMIT %d', $this->db->table('checkins'), $id, max(1, $limit));
        return array_map(static fn (array $r): Checkin => new Checkin(
            Dates::required($r['at']),
            (string) $r['ip'],
            (string) $r['plugin_version'],
            (int) $r['employees'],
            (int) $r['daily_workers'],
            (string) $r['mode_applied'],
            (string) $r['mode_sent']
        ), $rows);
    }

    public function purgeCheckins(\DateTimeImmutable $before, int $limit): int
    {
        return $this->db->exec('DELETE FROM %i WHERE at < %s ORDER BY id LIMIT %d', $this->db->table('checkins'), Dates::toDb($before), $limit);
    }

    /** @param array<string, string|null> $row */
    private static function licence(array $row): Licence
    {
        return new Licence(
            (int) $row['id'],
            (int) $row['company_id'],
            (string) $row['key_prefix'],
            (string) $row['site_host'],
            LicenceStatus::from((string) $row['status']),
            Dates::required($row['issued_at']),
            Dates::fromDb($row['rotated_at']),
            Dates::fromDb($row['revoked_at']),
            Dates::fromDb($row['last_check_at']),
            (string) $row['last_ip'],
            (string) $row['last_plugin_version'],
            $row['last_employees'] === null ? null : (int) $row['last_employees'],
            $row['last_daily_workers'] === null ? null : (int) $row['last_daily_workers'],
            (string) $row['last_mode_applied'],
            Dates::fromDb($row['last_mode_applied_at']),
            (string) $row['last_mode_sent'],
            (string) $row['refused_host'],
            Dates::fromDb($row['refused_at'])
        );
    }
}
