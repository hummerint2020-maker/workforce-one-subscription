<?php
/**
 * Phase 9.2 / 9.3 on staging: where one company stands in HQ, in a few lines Ahmed can paste into the chat.
 *   wp eval-file tools/staging/hq_status.php <company slug>
 * Read only. Prints no keys, tokens, emails or names.
 */

if (!defined('ABSPATH')) {
    exit(1);
}

global $wpdb;
$wfohq_p = $wpdb->prefix . 'wfohq_';
$wfohq_slug = isset($args[0]) ? sanitize_key((string) $args[0]) : '';
$wfohq_c = $wfohq_slug !== '' ? $wpdb->get_row($wpdb->prepare("SELECT id, slug, status, site_url, admin_invite_status FROM {$wfohq_p}companies WHERE slug = %s", $wfohq_slug), ARRAY_A) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
if (!is_array($wfohq_c)) {
    echo "No company with that slug.\n";
    exit(1);
}
$wfohq_id = (int) $wfohq_c['id'];
$wfohq_line = static function (string $label, array $row): void {
    echo str_pad($label, 14) . implode('  ', array_map(static fn ($k, $v): string => $k . '=' . ($v ?? '-'), array_keys($row), $row)) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output
};
echo 'HQ status at ' . gmdate('Y-m-d H:i') . " UTC\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
$wfohq_line('company', ['slug' => $wfohq_c['slug'], 'status' => $wfohq_c['status'], 'site' => $wfohq_c['site_url'], 'admin_invite' => $wfohq_c['admin_invite_status']]);
foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT id, status, status_source, billing_cycle, period_start, period_end, trial_ends_at FROM {$wfohq_p}subscriptions WHERE company_id = %d ORDER BY id", $wfohq_id), ARRAY_A) as $wfohq_row) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wfohq_line('subscription', $wfohq_row);
}
foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT number, kind, status, amount_minor, currency, covers_start, covers_end, due_at, paid_at FROM {$wfohq_p}invoices WHERE company_id = %d ORDER BY id", $wfohq_id), ARRAY_A) as $wfohq_row) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wfohq_line('invoice', $wfohq_row);
}
foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT kind, amount_minor, currency, method, received_at FROM {$wfohq_p}payments WHERE company_id = %d ORDER BY id", $wfohq_id), ARRAY_A) as $wfohq_row) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wfohq_line('payment', $wfohq_row);
}
foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT key_prefix, status, site_host, last_check_at, last_mode_sent, last_mode_applied, last_mode_applied_at, last_employees, last_daily_workers, last_plugin_version FROM {$wfohq_p}licences WHERE company_id = %d ORDER BY id", $wfohq_id), ARRAY_A) as $wfohq_row) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wfohq_line('licence', $wfohq_row);
}
foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT id, type, status, stage, result_code, failed_step, finished_at FROM {$wfohq_p}provisioning_jobs WHERE company_id = %d ORDER BY id", $wfohq_id), ARRAY_A) as $wfohq_row) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wfohq_line('site job', $wfohq_row);
}
