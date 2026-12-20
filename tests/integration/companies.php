<?php
/**
 * Adding a company (all or nothing), its statuses and archiving.
 */

use WfoHq\Companies\Domain\NewCompany;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "companies\n";
$plugin = Plugin::instance();
$p = $wpdb->prefix . 'wfohq_';
wp_set_current_user((int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID);

[$id, $versionId] = wfohq_new_company('add');
$company = $plugin->companies()->get($id);
wfohq_same('pending', $company?->status->value, 'a new company is pending');
$sub = $plugin->subscriptions()->liveForCompany($id);
wfohq_same('pending_setup', $sub?->status->value, 'with a pending_setup subscription');
wfohq_same($versionId, $sub?->planVersionId, 'on the chosen plan version');
wfohq_same(null, $sub?->periodStart, 'and no period yet');
wfohq_check($plugin->plans()->version($versionId)?->isUsed() === true, 'the version is now marked used (locked)');
wfohq_same(1, wfohq_audit_count('company.created', 'company', $id), 'company.created logged');
wfohq_same(1, wfohq_audit_count('subscription.created', 'subscription', $sub?->id ?? 0), 'subscription.created logged');
wfohq_same(25, $plugin->entitlements()->forCompany($id)?->limit('max_employees'), 'effective limit comes from the plan');

// A duplicate slug or a retired version leaves nothing behind.
$before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}companies"); // phpcs:ignore
wfohq_same('company.slug_taken', wfohq_error_code(static fn () => $plugin->companies()->add(NewCompany::from($company->slug, 'Again', 'x@example.com', '', '', ''), $versionId, 'monthly')), 'a duplicate slug is refused');
$planId = $plugin->plans()->createPlan('it_' . strtolower(wp_generate_password(6, false)), 'تجربة', 'Retired test', false, 99);
$entitlements = $plugin->plans()->version($versionId)->entitlements->all();
$retired = $plugin->plans()->createVersion($planId, 0, 0, 'EGP', new DateTimeImmutable('-1 day'), $entitlements);
$plugin->plans()->retireVersion($retired, 'test retire');
wfohq_same('plan_version.retired', wfohq_error_code(static fn () => $plugin->companies()->add(NewCompany::from('ret-' . strtolower(wp_generate_password(6, false)), 'R', 'r@example.com', '', '', ''), $retired, 'monthly')), 'a retired version is refused');
$future = $plugin->plans()->createVersion($planId, 0, 0, 'EGP', new DateTimeImmutable('+10 days'), $entitlements);
wfohq_same('plan_version.not_yet_valid', wfohq_error_code(static fn () => $plugin->companies()->add(NewCompany::from('fut-' . strtolower(wp_generate_password(6, false)), 'F', 'f@example.com', '', '', ''), $future, 'monthly')), 'a version that starts later is refused');
wfohq_same($before, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$p}companies"), 'no company row was left by the refusals'); // phpcs:ignore
wfohq_same(false, $plugin->plans()->version($future)?->isUsed(), 'and the refused version was not marked used');

// Statuses by hand.
wfohq_same('company.live_needs_site_url', wfohq_error_code(static fn () => $plugin->companies()->changeStatus($id, 'live', 'site is up')), 'live needs a site address');
wfohq_same('reason.required', wfohq_error_code(static fn () => $plugin->companies()->changeStatus($id, 'failed', '')), 'a reason is required');
$plugin->companies()->changeStatus($id, 'live', 'site is up', 'https://add.example.com');
wfohq_same('live', $plugin->companies()->get($id)?->status->value, 'live with a site address');
wfohq_same('company.transition_not_allowed', wfohq_error_code(static fn () => $plugin->companies()->changeStatus($id, 'pending', 'back')), 'live cannot go back to pending');
wfohq_same(1, wfohq_audit_count('company.status_changed', 'company', $id), 'status change logged');

// Archive: cancels a pending_setup subscription; any other live subscription blocks it.
wfohq_same('subscription.transition_not_allowed', wfohq_error_code(static fn () => $plugin->subscriptions()->changeStatus($sub->id, 'active', 'paid')), 'a subscription waiting for setup cannot be made active by hand (billing activates it)');
$plugin->subscriptions()->changeStatus($sub->id, 'trial', 'trial for two weeks');
wfohq_same('trial', $plugin->subscriptions()->liveForCompany($id)?->status->value, 'trial by hand');
wfohq_check($plugin->subscriptions()->liveForCompany($id)?->trialEndsAt !== null, 'trial has an end date');
$plugin->subscriptions()->changeStatus($sub->id, 'suspended', 'test');
wfohq_same('subscription.needs_activation', wfohq_error_code(static fn () => $plugin->subscriptions()->changeStatus($sub->id, 'active', 'paid')), 'a never-activated subscription cannot be made active by hand');
wfohq_same('company.archive_blocked', wfohq_error_code(static fn () => $plugin->companies()->changeStatus($id, 'archived', 'closed')), 'archiving is blocked by a live subscription');
wfohq_same('live', $plugin->companies()->get($id)?->status->value, 'and the company is unchanged');

[$id2] = wfohq_new_company('arch');
$sub2 = $plugin->subscriptions()->liveForCompany($id2);
$plugin->companies()->changeStatus($id2, 'archived', 'never went ahead');
wfohq_same('archived', $plugin->companies()->get($id2)?->status->value, 'archived');
wfohq_same(null, $plugin->subscriptions()->liveForCompany($id2), 'its pending_setup subscription was cancelled');
wfohq_same(1, wfohq_audit_count('subscription.status_changed', 'subscription', $sub2->id), 'the cancel was logged');
wfohq_same(null, $plugin->entitlements()->forCompany($id2), 'no live subscription: no entitlements');

wp_set_current_user(0);
wfohq_finish();
