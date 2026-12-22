<?php

namespace WfoHq\Companies\Application;

use WfoHq\Companies\Domain\Company;
use WfoHq\Companies\Domain\CompanyStatus;
use WfoHq\Companies\Domain\NewCompany;

interface CompanyRepository
{
    /** @return int the new id; throws DomainError company.slug_taken when the slug is already used */
    public function insert(NewCompany $company, \DateTimeImmutable $now): int;

    public function find(int $id, bool $forUpdate = false): ?Company;

    public function slugExists(string $slug): bool;

    public function updateStatus(int $id, CompanyStatus $status, string $siteUrl, \DateTimeImmutable $now): void;

    public function setAdminInviteStatus(int $id, string $status, \DateTimeImmutable $now): void;

    /** @return array{rows: list<Company>, total: int} */
    public function page(?CompanyStatus $status, string $search, int $page, int $perPage): array;
}
