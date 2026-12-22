<?php

namespace WfoHq\Companies\Infrastructure;

use WfoHq\Companies\Application\CompanyRepository;
use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Companies\Domain\NewCompany;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Errors\StorageError;

final class WpdbCompanyRepository implements CompanyRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    public function insert(NewCompany $company, \DateTimeImmutable $now): int
    {
        try {
            return $this->db->insert($this->db->table('companies'), [
                'slug' => $company->slug, 'name' => $company->name, 'contact_email' => $company->contactEmail,
                'contact_phone' => $company->contactPhone, 'status' => CompanyStatus::Pending->value, 'server_code' => $company->serverCode,
                'notes' => $company->notes, 'created_at' => Dates::toDb($now), 'updated_at' => Dates::toDb($now),
            ], ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']);
        } catch (StorageError $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                throw new DomainError('company.slug_taken', 'Another company already uses the slug ' . $company->slug . '.');
            }
            throw $e;
        }
    }

    public function find(int $id, bool $forUpdate = false): ?Company
    {
        $row = $this->db->row('SELECT * FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('companies'), $id);
        return $row === null ? null : self::company($row);
    }

    public function slugExists(string $slug): bool
    {
        return $this->db->var('SELECT id FROM %i WHERE slug = %s', $this->db->table('companies'), $slug) !== null;
    }

    public function updateStatus(int $id, CompanyStatus $status, string $siteUrl, \DateTimeImmutable $now): void
    {
        $this->db->exec(
            'UPDATE %i SET status = %s, site_url = %s, updated_at = %s WHERE id = %d',
            $this->db->table('companies'),
            $status->value,
            $siteUrl,
            Dates::toDb($now),
            $id
        );
    }

    public function setAdminInviteStatus(int $id, string $status, \DateTimeImmutable $now): void
    {
        $this->db->exec('UPDATE %i SET admin_invite_status = %s, updated_at = %s WHERE id = %d', $this->db->table('companies'), $status, Dates::toDb($now), $id);
    }

    public function page(?CompanyStatus $status, string $search, int $page, int $perPage): array
    {
        $where = '1 = 1';
        $args = [$this->db->table('companies')];
        if ($status !== null) {
            $where .= ' AND status = %s';
            $args[] = $status->value;
        }
        if ($search !== '') {
            $where .= ' AND (name LIKE %s OR slug LIKE %s)';
            $like = '%' . $this->db->escLike($search) . '%';
            $args[] = $like;
            $args[] = $like;
        }
        $total = (int) $this->db->var("SELECT COUNT(*) FROM %i WHERE {$where}", ...$args);
        $rows = $this->db->rows("SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", ...array_merge($args, [$perPage, ($page - 1) * $perPage]));
        return ['rows' => array_map([self::class, 'company'], $rows), 'total' => $total];
    }

    /** @param array<string, string|null> $row */
    private static function company(array $row): Company
    {
        return new Company(
            (int) $row['id'],
            (string) $row['slug'],
            (string) $row['name'],
            (string) $row['contact_email'],
            (string) $row['contact_phone'],
            CompanyStatus::from((string) $row['status']),
            (string) $row['site_url'],
            (string) $row['server_code'],
            (string) $row['admin_invite_status'],
            (string) $row['notes'],
            Dates::required($row['created_at'])
        );
    }
}
