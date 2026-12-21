<?php
/**
 * Checks a Workforce One HQ licence token without WordPress (format v1; docs/tasks/phase-3-licences.md).
 * The reference for the company plugin's own check (phase 4), written apart from HQ's code on purpose.
 *
 *   php tools/verify-licence.php --token=<token|@file|-> --site=<host> --nonce=<nonce> --key=<kid>=<public key> [--key=…] [--now=<unix time>]
 *
 * Exit 0: valid (prints the payload). 1: invalid (prints the reason). 2: wrong arguments. 3: PHP has no sodium.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

function wfohq_b64url_decode(string $text): ?string
{
    if (!preg_match('/^[A-Za-z0-9_-]*$/', $text) || strlen($text) % 4 === 1) {
        return null;
    }
    $bytes = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
    // Canonical only: re-encoding must give the same text (no changed unused bits).
    if ($bytes === false || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $text) {
        return null;
    }
    return $bytes;
}

function wfohq_refuse(string $reason): never
{
    fwrite(STDERR, "invalid: {$reason}\n");
    exit(1);
}

function wfohq_usage(string $why): never
{
    fwrite(STDERR, "{$why}\nUsage: php tools/verify-licence.php --token=<token|@file|-> --site=<host> --nonce=<nonce> --key=<kid>=<public key> [--now=<unix time>]\n");
    exit(2);
}

if (!function_exists('sodium_crypto_sign_verify_detached')) {
    fwrite(STDERR, "PHP has no sodium extension.\n");
    exit(3);
}

$token = $site = $nonce = null;
$now = time();
$keys = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/^--(token|site|nonce|key|now)=(.*)$/s', $arg, $m)) {
        wfohq_usage('Unknown argument: ' . $arg);
    }
    [, $name, $value] = $m;
    if ($name === 'key') {
        if (!preg_match('/^([a-z0-9]{1,16})=([A-Za-z0-9_-]{43})$/', $value, $k) || strlen((string) wfohq_b64url_decode($k[2])) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            wfohq_usage('--key must be <kid>=<43-character public key>.');
        }
        $keys[$k[1]] = wfohq_b64url_decode($k[2]);
    } elseif ($name === 'now') {
        if (!preg_match('/^\d{1,12}$/', $value)) {
            wfohq_usage('--now must be a unix time.');
        }
        $now = (int) $value;
    } else {
        $$name = $value;
    }
}
if ($token === null || $site === null || $nonce === null || $keys === []) {
    wfohq_usage('--token, --site, --nonce and at least one --key are required.');
}
if ($token === '-') {
    $token = (string) stream_get_contents(STDIN);
} elseif (str_starts_with($token, '@')) {
    $read = @file_get_contents(substr($token, 1));
    if ($read === false) {
        wfohq_usage('Cannot read ' . substr($token, 1));
    }
    $token = $read;
}
$token = trim($token);

$parts = explode('.', $token);
if (count($parts) !== 2 || strlen($token) > 8192) {
    wfohq_refuse('malformed');
}
$json = wfohq_b64url_decode($parts[0]);
$signature = wfohq_b64url_decode($parts[1]);
if ($json === null || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
    wfohq_refuse('malformed');
}
$payload = json_decode($json, true, 8);
if (!is_array($payload) || !is_string($payload['kid'] ?? null)) {
    wfohq_refuse('malformed');
}
if (!isset($keys[$payload['kid']])) {
    wfohq_refuse('unknown_kid');
}
if (!sodium_crypto_sign_verify_detached($signature, 'wfohq.licence.v1.' . $parts[0], $keys[$payload['kid']])) {
    wfohq_refuse('bad_signature');
}
if (($payload['v'] ?? null) !== 1) {
    wfohq_refuse('bad_version');
}
if (($payload['site'] ?? null) !== $site) {
    wfohq_refuse('site_mismatch');
}
if (!is_string($payload['nonce'] ?? null) || !hash_equals($payload['nonce'], $nonce)) {
    wfohq_refuse('nonce_mismatch');
}
if (!is_int($payload['iat'] ?? null) || $payload['iat'] > $now + 600) {
    wfohq_refuse('iat_future');
}
if (!is_int($payload['exp'] ?? null) || $payload['exp'] <= $now) {
    wfohq_refuse('expired');
}
echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
exit(0);
