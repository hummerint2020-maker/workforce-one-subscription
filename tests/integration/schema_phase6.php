<?php
/**
 * Phase 6 tables, keys and the new subscription columns; every migration runs twice.
 */

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "schema phase 6\n";
$p = $wpdb->prefix . 'wfohq_';
foreach (['invoices', 'payments', 'invoice_effects', 'invoice_counters', 'billing_emails'] as $table) {
    $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $p . $table), ARRAY_A);
    wfohq_same('InnoDB', $status['Engine'] ?? null, "{$table} exists and is InnoDB");
}
$unique = static fn (string $table): array => array_values(array_unique($wpdb->get_col("SHOW INDEX FROM {$p}{$table} WHERE Non_unique = 0", 2))); // phpcs:ignore
wfohq_same(['PRIMARY', 'number', 'renewal_live', 'initial_live'], $unique('invoices'), 'invoices: number, one live renewal per period, one live first invoice');
wfohq_same(['PRIMARY', 'source_ref'], $unique('payments'), 'payments: one row per source and reference');
wfohq_same(['PRIMARY'], $unique('invoice_effects'), 'invoice_effects: one effect per invoice');
wfohq_check(in_array('dedupe', $unique('billing_emails'), true), 'billing_emails: one email per dedupe key');
$columns = $wpdb->get_col($wpdb->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $p . 'subscriptions'));
foreach (['status_source', 'anchor_day', 'trial_started_at', 'next_plan_version_id', 'next_billing_cycle'] as $column) {
    wfohq_check(in_array($column, $columns, true), "subscriptions.{$column} exists");
}
foreach (['0010_create_invoices', '0011_create_payments', '0012_create_invoice_effects', '0013_create_invoice_counters', '0014_create_billing_emails', '0015_alter_subscriptions_billing'] as $file) {
    $migration = require WFOHQ_DIR . '/migrations/' . $file . '.php';
    wfohq_check(wfohq_throws(static fn () => $migration(\WfoHq\Plugin::instance()->db())) === null, $file . ' runs twice');
}

// Void frees the live keys; the number never comes back.
$now = gmdate('Y-m-d H:i:s');
$row = ['company_id' => 1, 'subscription_id' => 999999, 'kind' => 'initial', 'plan_version_id' => 1, 'billing_cycle' => 'monthly', 'subtotal_minor' => 1, 'amount_minor' => 1, 'status' => 'issued', 'issued_at' => $now, 'due_at' => $now, 'created_at' => $now, 'updated_at' => $now];
$wpdb->insert($p . 'invoices', ['number' => 'TEST-A'] + $row);
$first = (int) $wpdb->insert_id;
$wpdb->suppress_errors(true);
wfohq_same(false, $wpdb->insert($p . 'invoices', ['number' => 'TEST-B'] + $row), 'a second live first invoice is refused');
$wpdb->suppress_errors(false);
$wpdb->update($p . 'invoices', ['status' => 'void'], ['id' => $first]);
wfohq_same(1, (int) $wpdb->insert($p . 'invoices', ['number' => 'TEST-B'] + $row), 'after a void a new first invoice is accepted');
$wpdb->query($wpdb->prepare("DELETE FROM {$p}invoices WHERE subscription_id = %d", 999999)); // phpcs:ignore
wfohq_finish();
