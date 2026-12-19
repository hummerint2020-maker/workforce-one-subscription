<?php
/**
 * Phase 2 tables, the one-live-subscription key and the placeholder plans.
 */

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "schema phase 2\n";
$p = $wpdb->prefix . 'wfohq_';

foreach (['plans', 'plan_versions', 'plan_entitlements', 'companies', 'subscriptions', 'company_overrides'] as $table) {
    $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $p . $table), ARRAY_A);
    wfohq_same('InnoDB', $status['Engine'] ?? null, "{$table} exists and is InnoDB");
}
$keys = $wpdb->get_col("SHOW INDEX FROM {$p}subscriptions WHERE Non_unique = 0", 2); // phpcs:ignore
wfohq_check(in_array('one_live', $keys, true), 'subscriptions has the one_live unique key');

// Seed: three plans, version 1 each, 37 entitlements each; running the seed again changes nothing.
$counts = static fn (): string => $wpdb->get_var("SELECT CONCAT((SELECT COUNT(*) FROM {$p}plans WHERE code IN ('basic','pro','business')), '/', (SELECT COUNT(*) FROM {$p}plan_versions v JOIN {$p}plans pl ON pl.id = v.plan_id WHERE pl.code IN ('basic','pro','business')), '/', (SELECT COUNT(*) FROM {$p}plan_entitlements e JOIN {$p}plan_versions v ON v.id = e.plan_version_id JOIN {$p}plans pl ON pl.id = v.plan_id WHERE pl.code IN ('basic','pro','business')))"); // phpcs:ignore
wfohq_same('3/3/111', $counts(), 'seed: 3 plans, 3 versions, 3 x 37 entitlements');
$seed = require WFOHQ_DIR . '/migrations/0005_seed_placeholder_plans.php';
$seed(\WfoHq\Plugin::instance()->db());
wfohq_same('3/3/111', $counts(), 'running the seed again changes nothing');
$limits = $wpdb->get_results("SELECT pl.code, e.ent_value FROM {$p}plan_entitlements e JOIN {$p}plan_versions v ON v.id = e.plan_version_id JOIN {$p}plans pl ON pl.id = v.plan_id WHERE e.ent_key = 'max_employees' ORDER BY pl.sort", ARRAY_N); // phpcs:ignore
wfohq_same([['basic', '25'], ['pro', '100'], ['business', '300']], array_slice($limits, 0, 3), 'seed limits 25 / 100 / 300');

// The database itself refuses a second live subscription for one company; a cancelled one does not count.
$wpdb->query("INSERT INTO {$p}subscriptions (company_id, plan_version_id, status, billing_cycle, created_at, updated_at) VALUES (999999, 1, 'cancelled', 'monthly', UTC_TIMESTAMP(), UTC_TIMESTAMP())"); // phpcs:ignore
wfohq_same('', $wpdb->last_error, 'a cancelled subscription is fine');
$wpdb->query("INSERT INTO {$p}subscriptions (company_id, plan_version_id, status, billing_cycle, created_at, updated_at) VALUES (999999, 1, 'trial', 'monthly', UTC_TIMESTAMP(), UTC_TIMESTAMP())"); // phpcs:ignore
wfohq_same('', $wpdb->last_error, 'one live subscription is fine');
$suppressed = $wpdb->suppress_errors(true);
$wpdb->query("INSERT INTO {$p}subscriptions (company_id, plan_version_id, status, billing_cycle, created_at, updated_at) VALUES (999999, 1, 'pending_setup', 'monthly', UTC_TIMESTAMP(), UTC_TIMESTAMP())"); // phpcs:ignore
wfohq_check(str_contains($wpdb->last_error, 'Duplicate'), 'a second live subscription is refused by the database');
$wpdb->suppress_errors($suppressed);
$wpdb->query("DELETE FROM {$p}subscriptions WHERE company_id = 999999"); // phpcs:ignore -- test rows only

wfohq_finish();
