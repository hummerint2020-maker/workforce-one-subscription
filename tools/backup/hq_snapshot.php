<?php
/**
 * The business state of HQ in one fixed form, so a restored copy can be compared with the live site (Phase 9.1).
 * Run inside HQ: wp eval-file tools/backup/hq_snapshot.php > snapshot.json
 * hq_verify.php includes this file and compares a fresh snapshot of the restored copy with the saved one.
 * Read only. It holds no keys, tokens, emails or names: ids, statuses, dates and amounts.
 */

if (!defined('ABSPATH')) {
    exit(1);
}

if (!function_exists('wfohq_backup_snapshot')) {
    /** @return array<string, mixed> */
    function wfohq_backup_snapshot(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'wfohq_';
        $rows = static function (string $sql) use ($wpdb): array {
            $out = $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed queries with the table prefix only
            if ($wpdb->last_error !== '') {
                throw new RuntimeException('snapshot query failed: ' . $wpdb->last_error);
            }
            return is_array($out) ? $out : [];
        };
        $snap = [
            'format' => 1,
            'db_version' => (int) get_option('wfohq_db_version', 0),
            'companies' => $rows("SELECT id, slug, status, site_url, server_code, admin_invite_status FROM {$p}companies ORDER BY id"),
            'subscriptions' => $rows("SELECT id, company_id, plan_version_id, status, status_source, billing_cycle, period_start, period_end, activated_at, trial_ends_at, live_company_id FROM {$p}subscriptions ORDER BY id"),
            'invoices' => $rows("SELECT id, number, company_id, subscription_id, kind, status, amount_minor, tax_minor, currency, covers_start, covers_end, due_at, paid_at, voided_at FROM {$p}invoices ORDER BY id"),
            'payments' => $rows("SELECT id, invoice_id, kind, amount_minor, currency, method, source, source_ref, refund_of_payment_id, received_at FROM {$p}payments ORDER BY id"),
            'licences' => $rows("SELECT id, company_id, key_prefix, site_host, status, issued_at, revoked_at FROM {$p}licences ORDER BY id"),
            'jobs' => $rows("SELECT id, company_id, type, status, result_code, finished_at FROM {$p}provisioning_jobs ORDER BY id"),
            'signing_keys' => $rows("SELECT kid, public_key, retired_at FROM {$p}signing_keys ORDER BY kid"),
        ];
        $audit = $rows("SELECT COUNT(*) AS n, COALESCE(MAX(id), 0) AS max_id FROM {$p}audit_log")[0] ?? ['n' => 0, 'max_id' => 0];
        $hash = hash_init('sha256');
        $last = 0;
        do {
            $chunk = $rows("SELECT id, action, `at` FROM {$p}audit_log WHERE id > " . (int) $last . ' ORDER BY id LIMIT 5000');
            foreach ($chunk as $row) {
                hash_update($hash, $row['id'] . '|' . $row['action'] . '|' . $row['at'] . "\n");
                $last = (int) $row['id'];
            }
        } while (count($chunk) === 5000);
        $snap['audit'] = ['count' => (int) $audit['n'], 'max_id' => (int) $audit['max_id'], 'sha256' => hash_final($hash)];
        return $snap;
    }
}

if (!defined('WFOHQ_SNAPSHOT_LIBRARY')) {
    echo wp_json_encode(wfohq_backup_snapshot(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}
