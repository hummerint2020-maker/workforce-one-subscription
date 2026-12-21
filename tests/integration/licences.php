<?php
/**
 * Issuing, rotating, revoking a licence key and resetting its site binding, with the audit log.
 */

use WfoHq\Licensing\Domain\LicenceKey;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "licences\n";
$plugin = Plugin::instance();
$owner = (int) get_user_by('login', getenv('WFOHQ_OWNER') ?: 'admin')->ID;
wp_set_current_user($owner);
$service = $plugin->licences();
$p = $wpdb->prefix . 'wfohq_';
[$company] = wfohq_new_company('lic');

wfohq_same('reason.required', wfohq_error_code(static fn () => $service->issue($company, '')), 'issuing needs a reason');
$key = $service->issue($company, 'first site');
wfohq_same(43, strlen($key), 'the new key is 43 characters');
$licence = $service->forCompany($company);
wfohq_same(substr($key, 0, 8), $licence?->keyPrefix, 'HQ keeps its first 8 characters');
$stored = $wpdb->get_var($wpdb->prepare("SELECT key_hash FROM {$p}licences WHERE company_id = %d", $company)); // phpcs:ignore
wfohq_same(LicenceKey::parseBearer('Bearer ' . $key)?->hash(), $stored, 'and its SHA-256');
$leaks = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}audit_log WHERE details LIKE %s", '%' . $wpdb->esc_like($key) . '%')); // phpcs:ignore
$leaks += (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s", '%' . $wpdb->esc_like($key) . '%')); // phpcs:ignore
wfohq_same(0, $leaks, 'the plain key is stored nowhere (audit log, options)');
wfohq_same(1, wfohq_audit_count('licence.issued', 'licence', (int) $licence?->id), 'licence.issued logged');
$details = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT details FROM {$p}audit_log WHERE action = 'licence.issued' AND object_id = %s", (string) $licence?->id)), true); // phpcs:ignore
wfohq_same([substr($key, 0, 8), false], [$details['prefix'] ?? null, $details['reissue'] ?? null], 'the log names the prefix, not redacted');
wfohq_same('licence.exists', wfohq_error_code(static fn () => $service->issue($company, 'again')), 'a second key is refused');

wfohq_same('licence.changed_meanwhile', wfohq_error_code(static fn () => $service->rotate($company, 'XXXXXXXX', 'new laptop')), 'rotating needs the prefix shown on screen');
$newKey = $service->rotate($company, substr($key, 0, 8), 'leaked in an email');
wfohq_check($newKey !== $key, 'rotate gives a new key');
wfohq_same($licence?->id, $service->forCompany($company)?->id, 'the same licence row keeps its history');
wfohq_same('licence.changed_meanwhile', wfohq_error_code(static fn () => $service->rotate($company, substr($key, 0, 8), 'twice')), 'the same form sent twice rotates once');
$rotated = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}licences WHERE key_hash = %s", LicenceKey::parseBearer('Bearer ' . $key)?->hash())); // phpcs:ignore
wfohq_same(0, $rotated, 'the old key hash is gone');
wfohq_same(1, wfohq_audit_count('licence.rotated', 'licence', (int) $licence?->id), 'licence.rotated logged');

$service->revoke($company, substr($newKey, 0, 8), 'customer left');
wfohq_same('revoked', $service->forCompany($company)?->status->value, 'revoked');
wfohq_same('licence.not_found', wfohq_error_code(static fn () => $service->rotate($company, substr($newKey, 0, 8), 'x y z')), 'a revoked key cannot be rotated');
$again = $service->issue($company, 'customer back');
wfohq_same('active', $service->forCompany($company)?->status->value, 'issuing after a revoke makes it active again');
$details = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT details FROM {$p}audit_log WHERE action = 'licence.issued' AND object_id = %s ORDER BY id DESC LIMIT 1", (string) $licence?->id)), true); // phpcs:ignore
wfohq_same(true, $details['reissue'] ?? null, 'logged as a reissue');

$wpdb->query($wpdb->prepare("UPDATE {$p}licences SET site_host = 'old.example.com', refused_host = 'new.example.com' WHERE company_id = %d", $company)); // phpcs:ignore
$service->resetSite($company, substr($again, 0, 8), 'moved to a new domain');
$after = $service->forCompany($company);
wfohq_same(['', ''], [$after?->siteHost, $after?->refusedHost], 'reset clears the binding and the refused host');
wfohq_same(1, wfohq_audit_count('licence.site_reset', 'licence', (int) $licence?->id), 'licence.site_reset logged');

[$archived] = wfohq_new_company('arc');
$plugin->companies()->changeStatus($archived, 'archived', 'test archive');
wfohq_same('licence.company_archived', wfohq_error_code(static fn () => $service->issue($archived, 'too late')), 'an archived company gets no key');
wfohq_same('company.not_found', wfohq_error_code(static fn () => $service->issue(987654321, 'nobody')), 'an unknown company gets no key');

wp_set_current_user(0);
wfohq_finish();
