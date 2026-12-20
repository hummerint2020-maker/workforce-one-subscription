<?php
/**
 * Phase 3 tables and their unique keys.
 */

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "schema phase 3\n";
$p = $wpdb->prefix . 'wfohq_';
foreach (['signing_keys', 'licences', 'checkins', 'rate_hits'] as $table) {
    $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $p . $table), ARRAY_A);
    wfohq_same('InnoDB', $status['Engine'] ?? null, "{$table} exists and is InnoDB");
}
$unique = static fn (string $table): array => array_values(array_unique($wpdb->get_col("SHOW INDEX FROM {$p}{$table} WHERE Non_unique = 0", 2))); // phpcs:ignore
wfohq_same(['PRIMARY', 'company', 'key_hash'], $unique('licences'), 'licences: one per company, one per key hash');
wfohq_same(['PRIMARY', 'public_key'], $unique('signing_keys'), 'signing_keys: kid and public key unique');
wfohq_same(['PRIMARY'], $unique('rate_hits'), 'rate_hits: one row per bucket and window');
$collation = $wpdb->get_var($wpdb->prepare("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'key_hash'", $p . 'licences'));
wfohq_same('ascii_bin', $collation, 'key_hash compares byte for byte');

// Running the migrations again changes nothing.
foreach (['0006_create_signing_keys', '0007_create_licences', '0008_create_checkins', '0009_create_rate_hits'] as $file) {
    $migration = require WFOHQ_DIR . '/migrations/' . $file . '.php';
    wfohq_check(wfohq_throws(static fn () => $migration(\WfoHq\Plugin::instance()->db())) === null, $file . ' runs twice');
}
wfohq_finish();
