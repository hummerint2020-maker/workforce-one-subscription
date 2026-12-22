<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\EffectRepository;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Db;

final class WpdbEffectRepository implements EffectRepository
{
    public function __construct(private readonly Db $db)
    {
    }

    public function lockExists(int $invoiceId): bool
    {
        return $this->db->var('SELECT invoice_id FROM %i WHERE invoice_id = %d FOR UPDATE', $this->db->table('invoice_effects'), $invoiceId) !== null;
    }

    public function insert(int $invoiceId, int $subscriptionId, string $effect, array $before, array $after, int $appliedBy, \DateTimeImmutable $at): void
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        // A second insert for the same invoice fails on the primary key and rolls the whole change back.
        $this->db->insert($this->db->table('invoice_effects'), [
            'invoice_id' => $invoiceId, 'subscription_id' => $subscriptionId, 'effect' => $effect,
            'before_json' => (string) wp_json_encode($before, $flags), 'after_json' => (string) wp_json_encode($after, $flags),
            'applied_at' => Dates::toDb($at), 'applied_by' => $appliedBy,
        ], ['%d', '%d', '%s', '%s', '%s', '%s', '%d']);
    }

    public function reviewed(array $invoiceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $invoiceIds))));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $found = $this->db->rows("SELECT invoice_id FROM %i WHERE effect = 'review' AND invoice_id IN ({$placeholders})", $this->db->table('invoice_effects'), ...$ids);
        return array_map(static fn (array $row): int => (int) $row['invoice_id'], $found);
    }

    public function reviewedSince(\DateTimeImmutable $since): int
    {
        return (int) $this->db->var("SELECT COUNT(*) FROM %i WHERE effect = 'review' AND applied_at >= %s", $this->db->table('invoice_effects'), Dates::toDb($since));
    }

    public function find(int $invoiceId): ?array
    {
        $row = $this->db->row('SELECT effect, before_json, after_json, applied_at FROM %i WHERE invoice_id = %d', $this->db->table('invoice_effects'), $invoiceId);
        if ($row === null) {
            return null;
        }
        $before = json_decode((string) $row['before_json'], true);
        $after = json_decode((string) $row['after_json'], true);
        return ['effect' => (string) $row['effect'], 'before' => is_array($before) ? $before : [], 'after' => is_array($after) ? $after : [], 'applied_at' => (string) $row['applied_at']];
    }
}
