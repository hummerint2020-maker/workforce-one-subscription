<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\InvoiceRepository;
use WfoHq\Billing\Domain\Invoice;
use WfoHq\Billing\Domain\InvoiceKind;
use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;
use WfoHq\Subscriptions\Domain\BillingCycle;

final class WpdbInvoiceRepository implements InvoiceRepository
{
    private const COLUMNS = 'id, number, company_id, subscription_id, kind, plan_version_id, billing_cycle, covers_start, covers_end, subtotal_minor, tax_minor,
        amount_minor, currency, status, issued_at, due_at, paid_at, void_reason';

    public function __construct(private readonly Db $db)
    {
    }

    public function insert(array $row): ?int
    {
        return $this->db->insertUnlessDuplicate($this->db->table('invoices'), $row);
    }

    public function find(int $id, bool $forUpdate = false): ?Invoice
    {
        $row = $this->db->row('SELECT ' . self::COLUMNS . ' FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('invoices'), $id);
        return $row === null ? null : self::invoice($row);
    }

    public function renewalKeyUsed(string $renewalKey): bool
    {
        return $this->db->var('SELECT id FROM %i WHERE renewal_key = %s LIMIT 1', $this->db->table('invoices'), $renewalKey) !== null;
    }

    public function liveInitial(int $subscriptionId, bool $forUpdate = false): ?Invoice
    {
        $row = $this->db->row('SELECT ' . self::COLUMNS . ' FROM %i WHERE initial_live = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('invoices'), $subscriptionId);
        return $row === null ? null : self::invoice($row);
    }

    public function forSubscription(int $subscriptionId, int $limit = 50): array
    {
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . ' FROM %i WHERE subscription_id = %d ORDER BY id DESC LIMIT %d', $this->db->table('invoices'), $subscriptionId, $limit);
        return array_map([self::class, 'invoice'], $rows);
    }

    public function liveForSubscription(int $subscriptionId, bool $forUpdate = false): array
    {
        $rows = $this->db->rows(
            'SELECT ' . self::COLUMNS . " FROM %i WHERE subscription_id = %d AND status <> 'void' ORDER BY id" . ($forUpdate ? ' FOR UPDATE' : ''),
            $this->db->table('invoices'),
            $subscriptionId
        );
        return array_map([self::class, 'invoice'], $rows);
    }

    public function issued(int $limit): array
    {
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . " FROM %i WHERE status = 'issued' ORDER BY due_at, id LIMIT %d", $this->db->table('invoices'), $limit);
        return array_map([self::class, 'invoice'], $rows);
    }

    public function page(string $status, string $search, array $companyIds, int $page, int $perPage, \DateTimeImmutable $now): array
    {
        $where = '1 = 1';
        $args = [$this->db->table('invoices')];
        if (in_array($status, ['issued', 'paid', 'void'], true)) {
            $where .= ' AND status = %s';
            $args[] = $status;
        } elseif ($status === 'overdue') {
            $where .= " AND status = 'issued' AND due_at <= %s";
            $args[] = Dates::toDb($now);
        }
        if ($search !== '') {
            $or = 'number LIKE %s';
            $args[] = '%' . $this->db->escLike($search) . '%';
            $ids = array_values(array_unique(array_filter(array_map('intval', $companyIds))));
            if ($ids !== []) {
                $or .= ' OR company_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')';
                array_push($args, ...$ids);
            }
            $where .= ' AND (' . $or . ')';
        }
        $total = (int) $this->db->var("SELECT COUNT(*) FROM %i WHERE {$where}", ...$args);
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . " FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", ...$args, ...[$perPage, ($page - 1) * $perPage]);
        return ['rows' => array_map([self::class, 'invoice'], $rows), 'total' => $total];
    }

    public function markPaid(int $id, \DateTimeImmutable $at): void
    {
        $this->db->exec("UPDATE %i SET status = 'paid', paid_at = %s, updated_at = %s WHERE id = %d AND status = 'issued'", $this->db->table('invoices'), Dates::toDb($at), Dates::toDb($at), $id);
    }

    public function markVoid(int $id, string $reason, \DateTimeImmutable $at): void
    {
        $this->db->exec("UPDATE %i SET status = 'void', voided_at = %s, void_reason = %s, updated_at = %s WHERE id = %d AND status = 'issued'", $this->db->table('invoices'), Dates::toDb($at), $reason, Dates::toDb($at), $id);
    }

    public function setCovers(int $id, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeImmutable $now): void
    {
        $this->db->exec('UPDATE %i SET covers_start = %s, covers_end = %s, updated_at = %s WHERE id = %d', $this->db->table('invoices'), Dates::toDb($start), Dates::toDb($end), Dates::toDb($now), $id);
    }

    public function nextNumber(string $series): int
    {
        $table = $this->db->table('invoice_counters');
        $this->db->exec('INSERT INTO %i (series, last_number) VALUES (%s, 0) ON DUPLICATE KEY UPDATE series = series', $table, $series);
        $last = (int) $this->db->var('SELECT last_number FROM %i WHERE series = %s FOR UPDATE', $table, $series);
        $this->db->exec('UPDATE %i SET last_number = %d WHERE series = %s', $table, $last + 1, $series);
        return $last + 1;
    }

    /** @param array<string, string|null> $row */
    private static function invoice(array $row): Invoice
    {
        return new Invoice(
            (int) $row['id'],
            (string) $row['number'],
            (int) $row['company_id'],
            (int) $row['subscription_id'],
            InvoiceKind::from((string) $row['kind']),
            (int) $row['plan_version_id'],
            BillingCycle::from((string) $row['billing_cycle']),
            Dates::fromDb($row['covers_start']),
            Dates::fromDb($row['covers_end']),
            (int) $row['subtotal_minor'],
            (int) $row['tax_minor'],
            (int) $row['amount_minor'],
            (string) $row['currency'],
            InvoiceStatus::from((string) $row['status']),
            Dates::required($row['issued_at']),
            Dates::required($row['due_at']),
            Dates::fromDb($row['paid_at']),
            (string) $row['void_reason']
        );
    }
}
