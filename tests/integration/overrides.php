<?php
/**
 * Exceptions (overrides) and the effective entitlements, on a fixed clock.
 */

use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\WpdbAuditStore;
use WfoHq\Platform\Audit\WpRequestContext;
use WfoHq\Platform\Clock\FrozenClock;
use WfoHq\Plugin;
use WfoHq\Subscriptions\Application\EntitlementsService;
use WfoHq\Subscriptions\Application\OverrideService;
use WfoHq\Subscriptions\Infrastructure\WpdbOverrideRepository;
use WfoHq\Subscriptions\Infrastructure\WpdbSubscriptionRepository;

require_once __DIR__ . '/lib.php';
echo "overrides\n";
$plugin = Plugin::instance();
$owner = (int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID;
wp_set_current_user($owner);
[$company] = wfohq_new_company('ovr');

// Services on a clock the test moves (the repositories and the transaction are the real ones).
$clock = new FrozenClock(gmdate('Y-m-d H:i:s'));
$db = $plugin->db();
$audit = new Audit(new WpdbAuditStore($db), $clock, new WpRequestContext());
$overrides = new OverrideService(new WpdbOverrideRepository($db), new WpdbSubscriptionRepository($db), $plugin->transaction(), $audit, $clock, new WpRequestContext());
$entitlements = new EntitlementsService(new WpdbSubscriptionRepository($db), new WpdbOverrideRepository($db), $plugin->plans(), $clock);
$at = static fn (string $modify): DateTimeImmutable => $clock->now()->modify($modify);

wfohq_same(25, $entitlements->forCompany($company)?->limit('max_employees'), 'without an exception: the plan limit');
$first = $overrides->add($company, 'max_employees', '35', $at('+30 days'), 'busy season');
wfohq_same(35, $entitlements->forCompany($company)?->limit('max_employees'), 'with an exception: its value');
wfohq_same($first, $entitlements->forCompany($company)?->overrideFor('max_employees'), 'and it says which exception set it');
wfohq_same(1, wfohq_audit_count('override.added', 'override', $first), 'override.added logged');
$details = json_decode((string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT details FROM {$GLOBALS['wpdb']->prefix}wfohq_audit_log WHERE action = 'override.added' AND object_id = %s", (string) $first)), true); // phpcs:ignore
wfohq_same(['max_employees', '35'], [$details['entitlement'] ?? null, $details['value'] ?? null], 'the log names the entitlement and the value');

$off = $overrides->add($company, 'feature.whatsapp', '0', $at('+7 days'), 'unpaid add-on');
wfohq_same(false, $entitlements->forCompany($company)?->feature('whatsapp'), 'an exception can turn a feature off');

// A new exception on the same key ends the old one.
$second = $overrides->add($company, 'max_employees', '40', $at('+10 days'), 'more staff');
wfohq_same(40, $entitlements->forCompany($company)?->limit('max_employees'), 'the newer exception replaces the older one');
wfohq_same(1, wfohq_audit_count('override.ended', 'override', $first), 'the older one was ended and logged');

// Expiry: at the expiry moment it no longer applies.
$clock->set($at('+7 days')->format('Y-m-d H:i:s'));
wfohq_same(true, $entitlements->forCompany($company)?->feature('whatsapp'), 'at its expiry moment the exception has ended');
wfohq_same(40, $entitlements->forCompany($company)?->limit('max_employees'), 'the other exception still applies');

// Ending early.
$overrides->end($second, 'not needed');
wfohq_same(25, $entitlements->forCompany($company)?->limit('max_employees'), 'ended early: back to the plan');
wfohq_same('override.already_ended', wfohq_error_code(static fn () => $overrides->end($second, 'again')), 'cannot end twice');
wfohq_same('override.expiry_in_past', wfohq_error_code(static fn () => $overrides->add($company, 'max_employees', '30', $at('-1 minute'), 'late')), 'the end must be in the future');
wfohq_same('entitlement.value_invalid', wfohq_error_code(static fn () => $overrides->add($company, 'feature.breaks', 'yes', $at('+1 day'), 'bad value')), 'values are checked');
wfohq_same('entitlement.unknown_key', wfohq_error_code(static fn () => $overrides->add($company, 'max_cats', '3', $at('+1 day'), 'bad key')), 'keys are checked');

$recent = $overrides->recentFor($company);
wfohq_same($owner, (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare("SELECT created_by FROM {$GLOBALS['wpdb']->prefix}wfohq_company_overrides WHERE id = %d", $off)), 'created_by is the user who added it'); // phpcs:ignore
wfohq_same(3, count($recent), 'three exceptions on record, ended ones kept');

// Archived (cancelled) company: no subscription, no exception.
[$gone] = wfohq_new_company('ovr-gone');
$plugin->companies()->changeStatus($gone, 'archived', 'test');
wfohq_same('override.no_subscription', wfohq_error_code(static fn () => $overrides->add($gone, 'max_employees', '30', $at('+1 day'), 'none')), 'no live subscription, no exception');

wp_set_current_user(0);
wfohq_finish();
