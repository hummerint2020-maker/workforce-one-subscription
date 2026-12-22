<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\PaymentRepository;
use WfoHq\Billing\Domain\Payment;
use WfoHq\Billing\Domain\PaymentKind;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;

final class WpdbPaymentRepository implements PaymentRepository
{
    private const COLUMNS = 'id, invoice_id, subscription_id, company_id, kind, amount_minor, method, source, source_ref, refund_of_payment_id, received_at, note, recorded_by';

    public function __construct(private readonly Db $db)
    {
    }

    public function insert(array $row): ?int
    {
        return $this->db->insertUnlessDuplicate($this->db->table('payments'), $row);
    }

    public function find(int $id, bool $forUpdate = false): ?Payment
    {
        $row = $this->db->row('SELECT ' . self::COLUMNS . ' FROM %i WHERE id = %d' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('payments'), $id);
        return $row === null ? null : self::payment($row);
    }

    public function bySourceRef(string $source, string $sourceRef, bool $forUpdate = false): ?Payment
    {
        $row = $this->db->row('SELECT ' . self::COLUMNS . ' FROM %i WHERE source = %s AND source_ref = %s' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('payments'), $source, $sourceRef);
        return $row === null ? null : self::payment($row);
    }

    public function forInvoice(int $invoiceId, bool $forUpdate = false): array
    {
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . ' FROM %i WHERE invoice_id = %d ORDER BY id' . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('payments'), $invoiceId);
        return array_map([self::class, 'payment'], $rows);
    }

    public function forInvoices(array $invoiceIds, bool $forUpdate = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $invoiceIds))));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . " FROM %i WHERE invoice_id IN ({$placeholders}) ORDER BY id" . ($forUpdate ? ' FOR UPDATE' : ''), $this->db->table('payments'), ...$ids);
        $out = [];
        foreach ($rows as $row) {
            $payment = self::payment($row);
            $out[$payment->invoiceId][] = $payment;
        }
        return $out;
    }

    public function since(\DateTimeImmutable $since, int $limit): array
    {
        $rows = $this->db->rows('SELECT ' . self::COLUMNS . ' FROM %i WHERE created_at >= %s ORDER BY id LIMIT %d', $this->db->table('payments'), Dates::toDb($since), $limit);
        return array_map([self::class, 'payment'], $rows);
    }

    /** @param array<string, string|null> $row */
    private static function payment(array $row): Payment
    {
        return new Payment(
            (int) $row['id'],
            (int) $row['invoice_id'],
            (int) $row['subscription_id'],
            (int) $row['company_id'],
            PaymentKind::from((string) $row['kind']),
            (int) $row['amount_minor'],
            (string) $row['method'],
            (string) $row['source'],
            (string) $row['source_ref'],
            $row['refund_of_payment_id'] !== null ? (int) $row['refund_of_payment_id'] : null,
            Dates::required($row['received_at']),
            (string) $row['note'],
            (int) $row['recorded_by']
        );
    }
}
