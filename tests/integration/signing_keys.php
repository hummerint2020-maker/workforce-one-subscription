<?php
/**
 * The signer refuses anything doubtful about its key file; the register refuses duplicates and retiring the key in use.
 */

use WfoHq\Licensing\Domain\Base64Url;
use WfoHq\Licensing\Infrastructure\FileSigner;
use WfoHq\Licensing\Infrastructure\KeyFile;
use WfoHq\Licensing\Infrastructure\WpdbSigningKeyRepository;
use WfoHq\Plugin;

require_once __DIR__ . '/lib.php';
global $wpdb;
echo "signing keys\n";
$plugin = Plugin::instance();
$service = $plugin->signingKeys();
$repo = new WpdbSigningKeyRepository($plugin->db());
$dir = sys_get_temp_dir() . '/wfohq-signer-test-' . wp_generate_password(6, false);
mkdir($dir, 0700);
$write = static function (string $name, string $contents, int $mode = 0400) use ($dir): string {
    $path = $dir . '/' . $name;
    file_put_contents($path, $contents);
    chmod($path, $mode);
    return $path;
};
$reason = static fn (?string $path, ?string $wordpress = null): string => (string) (new FileSigner($repo, $path, [$wordpress ?? ABSPATH]))->problem()?->reason;

// A second key registered for these tests.
$pair = sodium_crypto_sign_keypair();
$kid = 't' . strtolower(wp_generate_password(8, false, false));
$key = $service->register($kid, Base64Url::encode(sodium_crypto_sign_publickey($pair)));
wfohq_same(1, wfohq_audit_count('signing_key.created', 'signing_key', $kid), 'signing_key.created logged');
$details = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT details FROM {$wpdb->prefix}wfohq_audit_log WHERE action = 'signing_key.created' AND object_id = %s", $kid)), true); // phpcs:ignore
wfohq_same([$kid, $key->fingerprint()], [$details['kid'] ?? null, $details['fingerprint'] ?? null], 'the log keeps the kid and the fingerprint');
wfohq_same('signing_key.exists', wfohq_error_code(static fn () => $service->register($kid, Base64Url::encode(random_bytes(32)))), 'a used kid is refused');
wfohq_same('signing_key.exists', wfohq_error_code(static fn () => $service->register('x' . substr($kid, 1), $key->publicKey)), 'a registered public key is refused');

$good = $write('good.key', KeyFile::line($kid, sodium_crypto_sign_secretkey($pair)));
wfohq_same('', $reason($good), 'a good file signs');
$signer = new FileSigner($repo, $good, [ABSPATH]);
wfohq_check(sodium_crypto_sign_verify_detached($signer->sign('hello'), 'hello', sodium_crypto_sign_publickey($pair)), 'and the signature verifies');
wfohq_same('not_configured', $reason(null), 'no constant: not_configured');
wfohq_same('relative_path', $reason('keys/hq.key'), 'a relative path is refused');
wfohq_same('unreadable', $reason($dir . '/missing.key'), 'a missing file is refused');
wfohq_same('permissions', $reason($write('open.key', KeyFile::line($kid, sodium_crypto_sign_secretkey($pair)), 0644)), 'a file others can read is refused');
wfohq_same('inside_wordpress', $reason($good, $dir), 'a file inside the WordPress folder (or wp-content) is refused');
wfohq_same('malformed', $reason($write('bad.key', "wfohq-ed25519-v1 {$kid} nonsense\n")), 'a malformed file is refused');
$stranger = sodium_crypto_sign_keypair();
wfohq_same('unknown_kid', $reason($write('stranger.key', KeyFile::line('zz' . substr($kid, 2), sodium_crypto_sign_secretkey($stranger)))), 'an unregistered kid is refused');
$forged = substr(sodium_crypto_sign_secretkey($stranger), 0, 32) . sodium_crypto_sign_publickey($pair);
wfohq_same('mismatch', $reason($write('forged.key', KeyFile::line($kid, $forged))), 'another seed followed by the registered public key is refused (the pair is rebuilt from the seed)');
wfohq_same('mismatch', $reason($write('swapped.key', KeyFile::line($kid, sodium_crypto_sign_secretkey($stranger)))), 'a secret that does not match the registered public key is refused');

wfohq_same('signing_key.in_use', wfohq_error_code(static fn () => $service->retire($kid, 'rotation done', $kid)), 'the key in use cannot be retired');
$service->retire($kid, 'test key no longer needed', null);
wfohq_same(1, wfohq_audit_count('signing_key.retired', 'signing_key', $kid), 'signing_key.retired logged');
wfohq_same('retired', $reason($good), 'a retired key no longer signs');
wfohq_same('signing_key.retired', wfohq_error_code(static fn () => $service->retire($kid, 'again please', null)), 'retiring twice is refused');

foreach (glob($dir . '/*') ?: [] as $file) {
    chmod($file, 0600);
    unlink($file);
}
rmdir($dir);
wfohq_finish();
