<?php

namespace WfoHq\Licensing\Domain;

/**
 * The signed licence: base64url(payload JSON) "." base64url(Ed25519 signature of "wfohq.licence.v1." + base64url(payload)).
 * HQ builds it; verify() is the reference the company plugin follows (phase 4) and the tests use.
 */
final class Token
{
    public const CONTEXT = 'wfohq.licence.v1.';

    public const MAX_IAT_SKEW = 600;

    public static function encodedPayload(string $payloadJson): string
    {
        return Base64Url::encode($payloadJson);
    }

    /** The exact bytes that are signed. */
    public static function message(string $encodedPayload): string
    {
        return self::CONTEXT . $encodedPayload;
    }

    public static function join(string $encodedPayload, string $signature): string
    {
        return $encodedPayload . '.' . Base64Url::encode($signature);
    }

    /**
     * Checks a token the way the company site will. Returns the payload, or the reason it is refused.
     *
     * @param array<string, string> $publicKeys kid => 32-byte Ed25519 public key
     * @return array{ok: bool, reason: string, payload: array<string, mixed>}
     */
    public static function verify(string $token, array $publicKeys, string $site, string $nonce, int $now): array
    {
        $refuse = static fn (string $reason): array => ['ok' => false, 'reason' => $reason, 'payload' => []];
        $parts = explode('.', $token);
        if (count($parts) !== 2 || strlen($token) > 8192) {
            return $refuse('malformed');
        }
        $json = Base64Url::decode($parts[0]);
        $signature = Base64Url::decode($parts[1]);
        if ($json === null || $signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return $refuse('malformed');
        }
        $payload = json_decode($json, true, 8);
        if (!is_array($payload) || !is_string($payload['kid'] ?? null)) {
            return $refuse('malformed');
        }
        $key = $publicKeys[$payload['kid']] ?? null;
        if ($key === null || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $refuse('unknown_kid');
        }
        if (!sodium_crypto_sign_verify_detached($signature, self::message($parts[0]), $key)) {
            return $refuse('bad_signature');
        }
        if (($payload['v'] ?? null) !== LicencePayload::VERSION) {
            return $refuse('bad_version');
        }
        if (($payload['site'] ?? null) !== $site) {
            return $refuse('site_mismatch');
        }
        if (!is_string($payload['nonce'] ?? null) || !hash_equals($payload['nonce'], $nonce)) {
            return $refuse('nonce_mismatch');
        }
        if (!is_int($payload['iat'] ?? null) || $payload['iat'] > $now + self::MAX_IAT_SKEW) {
            return $refuse('iat_future');
        }
        if (!is_int($payload['exp'] ?? null) || $payload['exp'] <= $now) {
            return $refuse('expired');
        }
        return ['ok' => true, 'reason' => '', 'payload' => $payload];
    }
}
