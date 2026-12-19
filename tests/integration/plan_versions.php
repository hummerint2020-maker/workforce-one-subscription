<?php
/**
 * Plan versions: edit an unused one, refuse a used one, and the race between an edit and a first use.
 */

use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "plan versions\n";
$plugin = Plugin::instance();
$plans = $plugin->plans();
wp_set_current_user((int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID);

$base = $plans->version($plans->selectableVersions()[0]['version']->id)->entitlements->all();
$planId = $plans->createPlan('pv_' . strtolower(wp_generate_password(6, false)), 'نسخ', 'Versions test', false, 98);
wfohq_same(1, wfohq_audit_count('plan.created', 'plan', $planId), 'plan.created logged');
wfohq_same('plan.code_taken', wfohq_error_code(static fn () => $plans->createPlan($plans->plan($planId)->code, 'x', 'x', false, 0)), 'a plan code is unique');

$v1 = $plans->createVersion($planId, 15000, 150000, 'EGP', new DateTimeImmutable('-1 hour'), $base);
$v2 = $plans->createVersion($planId, 20000, 200000, 'EGP', new DateTimeImmutable('-1 hour'), $base, $v1);
wfohq_same([2, 1], array_map(static fn ($v) => $v->version, $plans->versionsOf($planId)), 'versions are numbered 1, 2 (newest first)');

// An unused version can be edited, and the edit is logged with before and after.
$edited = $base;
$edited['max_employees'] = '60';
$edited['feature.whatsapp'] = '0';
$plans->updateVersion($v1, 16000, 160000, 'EGP', new DateTimeImmutable('-1 hour'), $edited);
$after = $plans->version($v1);
wfohq_same(16000, $after?->priceMonthlyMinor, 'price edited');
wfohq_same('60', $after?->entitlements->get('max_employees'), 'limit edited');
wfohq_same('0', $after?->entitlements->get('feature.whatsapp'), 'feature edited');
wfohq_same(1, wfohq_audit_count('plan_version.updated', 'plan_version', $v1), 'plan_version.updated logged');
wfohq_same('entitlement.incomplete', wfohq_error_code(static fn () => $plans->updateVersion($v1, 0, 0, 'EGP', new DateTimeImmutable(), ['max_employees' => '1'])), 'an incomplete set is refused');

// Once a company uses it, it is frozen.
$slug = 'pv-' . strtolower(wp_generate_password(8, false));
$company = $plugin->companies()->add(\WfoHq\Companies\Domain\NewCompany::from($slug, 'PV', 'pv@example.com', '', '', ''), $v1, 'yearly');
wfohq_same('plan_version.in_use', wfohq_error_code(static fn () => $plans->updateVersion($v1, 1, 1, 'EGP', new DateTimeImmutable(), $base)), 'a used version cannot be edited');
wfohq_same(16000, $plans->version($v1)?->priceMonthlyMinor, 'and it did not change');
wfohq_same(60, $plugin->entitlements()->forCompany($company)?->limit('max_employees'), 'the company keeps the version it took');

// Retire: new companies can no longer take it; it stays for the companies on it.
$plans->retireVersion($v2, 'replaced');
wfohq_same('plan_version.already_retired', wfohq_error_code(static fn () => $plans->retireVersion($v2, 'again')), 'retired once');
wfohq_check(!in_array($v2, array_map(static fn ($c) => $c['version']->id, $plans->selectableVersions()), true), 'a retired version is not offered');

// The race: another request is creating a subscription on v3 (holds its row lock). The edit waits instead of
// changing it underneath, then sees it used and refuses.
$v3 = $plans->createVersion($planId, 100, 1000, 'EGP', new DateTimeImmutable('-1 hour'), $base);
$other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
$versions = $wpdb->prefix . 'wfohq_plan_versions';
$other->query('START TRANSACTION');
$other->get_row($other->prepare("SELECT id FROM {$versions} WHERE id = %d FOR UPDATE", $v3)); // phpcs:ignore
$wpdb->query('SET SESSION innodb_lock_wait_timeout = 1');
$suppressed = $wpdb->suppress_errors(true);
$e = wfohq_throws(static fn () => $plans->updateVersion($v3, 1, 1, 'EGP', new DateTimeImmutable('-1 hour'), $base));
$wpdb->suppress_errors($suppressed);
wfohq_check($e instanceof \WfoHq\Platform\Errors\StorageError && str_contains($e->getMessage(), 'Lock wait'), 'the edit waits on the first use (lock wait), it does not slip past');
wfohq_same(100, $plans->version($v3)?->priceMonthlyMinor, 'nothing changed while the other request held it');
$other->query($other->prepare("UPDATE {$versions} SET first_used_at = UTC_TIMESTAMP() WHERE id = %d", $v3)); // phpcs:ignore -- the other request's first use
$other->query('COMMIT');
$other->close();
$wpdb->query('SET SESSION innodb_lock_wait_timeout = 50');
wfohq_same('plan_version.in_use', wfohq_error_code(static fn () => $plans->updateVersion($v3, 1, 1, 'EGP', new DateTimeImmutable('-1 hour'), $base)), 'after it commits, the edit sees the version used and refuses');

wp_set_current_user(0);
wfohq_finish();
