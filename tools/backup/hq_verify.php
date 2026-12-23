<?php
/**
 * Checks a restored copy of HQ (Phase 9.1). Run by hq_restore.sh inside the restored copy:
 *   wp eval-file tools/backup/hq_verify.php <saved snapshot.json>
 * Prints PASS / FAIL lines and exits 1 on any FAIL. Read only, apart from one sign-and-verify in memory.
 */

if (!defined('ABSPATH')) {
    exit(1);
}

define('WFOHQ_SNAPSHOT_LIBRARY', true);
require __DIR__ . '/hq_snapshot.php';

global $wpdb;
$wfohq_failed = 0;
$wfohq_check = static function (string $what, bool $ok, string $detail = '') use (&$wfohq_failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : '  | ' . $detail) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output
    $wfohq_failed += $ok ? 0 : 1;
};

$wfohq_file = isset($args[0]) ? (string) $args[0] : '';
$wfohq_saved = is_readable($wfohq_file) ? json_decode((string) file_get_contents($wfohq_file), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file
$wfohq_check('the saved snapshot can be read', is_array($wfohq_saved));
$wfohq_now = wfohq_backup_snapshot();

// 1. The business state is the same as when the backup was made.
foreach (['companies', 'subscriptions', 'invoices', 'payments', 'licences', 'jobs', 'signing_keys', 'audit', 'db_version', 'tables'] as $wfohq_part) {
    $wfohq_a = is_array($wfohq_saved) ? ($wfohq_saved[$wfohq_part] ?? null) : null;
    $wfohq_b = $wfohq_now[$wfohq_part];
    $wfohq_n = is_array($wfohq_b) && array_is_list($wfohq_b) ? ' (' . count($wfohq_b) . ')' : '';
    $wfohq_detail = 'differs from the backup';
    if ($wfohq_part === 'tables' && is_array($wfohq_a)) {
        $wfohq_diff = [];
        foreach (array_unique(array_merge(array_keys($wfohq_a), array_keys($wfohq_b))) as $wfohq_t) {
            if (($wfohq_a[$wfohq_t] ?? null) !== ($wfohq_b[$wfohq_t] ?? null)) {
                $wfohq_diff[] = $wfohq_t;
            }
        }
        $wfohq_detail = 'tables that differ: ' . implode(', ', $wfohq_diff);
        $wfohq_n = ' (' . count($wfohq_b) . ' tables)';
    }
    $wfohq_check('same ' . $wfohq_part . $wfohq_n, $wfohq_a === $wfohq_b, $wfohq_detail);
}

// 2. The schema is the one this HQ code expects.
$wfohq_check('migrations current', (int) get_option('wfohq_db_version', 0) === \WfoHq\Platform\Migrations\Migrations::LATEST,
    'database ' . (int) get_option('wfohq_db_version', 0) . ', code ' . \WfoHq\Platform\Migrations\Migrations::LATEST);

// 3. Money rules that must always hold.
$wfohq_p = $wpdb->prefix . 'wfohq_';
$wfohq_dupes = (int) $wpdb->get_var("SELECT COUNT(*) FROM (SELECT source, source_ref FROM {$wfohq_p}payments WHERE source_ref <> '' GROUP BY source, source_ref HAVING COUNT(*) > 1) d"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wfohq_check('payments unique by source and reference', $wfohq_dupes === 0, $wfohq_dupes . ' duplicates');
$wfohq_unpaid = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wfohq_p}invoices WHERE status = 'paid' AND paid_at IS NULL"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wfohq_check('every paid invoice has its paid date', $wfohq_unpaid === 0, $wfohq_unpaid . ' without');

// 4. The restored signing key is the one HQ's active key row names, and it signs.
$wfohq_path = defined('WFOHQ_SIGNING_KEY_FILE') ? (string) constant('WFOHQ_SIGNING_KEY_FILE') : '';
$wfohq_text = $wfohq_path !== '' && is_readable($wfohq_path) ? (string) file_get_contents($wfohq_path) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the restored key file
$wfohq_key = $wfohq_text !== '' ? \WfoHq\Licensing\Infrastructure\KeyFile::parse($wfohq_text) : null;
$wfohq_check('the signing key file was restored and reads', $wfohq_key !== null);
if ($wfohq_key !== null) {
    $wfohq_public = sodium_crypto_sign_publickey_from_secretkey($wfohq_key['secret']);
    $wfohq_row = $wpdb->get_row($wpdb->prepare("SELECT public_key, retired_at FROM {$wfohq_p}signing_keys WHERE kid = %s", $wfohq_key['kid']), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    $wfohq_encoded = \WfoHq\Licensing\Domain\Base64Url::encode($wfohq_public);
    $wfohq_check('the key matches its registered public key (' . $wfohq_key['kid'] . ')', is_array($wfohq_row) && hash_equals((string) $wfohq_row['public_key'], $wfohq_encoded) && $wfohq_row['retired_at'] === null);
    $wfohq_msg = 'restore-check ' . gmdate('c');
    $wfohq_check('it signs, and the signature verifies', sodium_crypto_sign_verify_detached(sodium_crypto_sign_detached($wfohq_msg, $wfohq_key['secret']), $wfohq_msg, $wfohq_public));
    sodium_memzero($wfohq_key['secret']);
}

echo $wfohq_failed === 0 ? "RESTORE CHECK PASSED\n" : "RESTORE CHECK FAILED ({$wfohq_failed})\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
exit($wfohq_failed === 0 ? 0 : 1);
