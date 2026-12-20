<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Domain\Base64Url;

/**
 * The signing key file: one line "wfohq-ed25519-v1 <kid> <base64url of the 64-byte sodium secret key>".
 */
final class KeyFile
{
    public const HEADER = 'wfohq-ed25519-v1';

    public static function line(string $kid, string $secretKey): string
    {
        return self::HEADER . ' ' . $kid . ' ' . Base64Url::encode($secretKey) . "\n";
    }

    /** @return array{kid: string, secret: string}|null */
    public static function parse(string $contents): ?array
    {
        if (!preg_match('/^' . self::HEADER . ' ([a-z0-9]{1,16}) ([A-Za-z0-9_-]{86})\r?\n?$/D', $contents, $m)) {
            return null;
        }
        $secret = Base64Url::decode($m[2]);
        if ($secret === null || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return null;
        }
        return ['kid' => $m[1], 'secret' => $secret];
    }

    /** True when $path is $dir itself or inside it (both resolved). */
    public static function isInside(string $path, string $dir): bool
    {
        $dir = realpath($dir);
        if ($dir === false) {
            return false;
        }
        $dir = rtrim($dir, '/') . '/';
        return str_starts_with(rtrim($path, '/') . '/', $dir);
    }
}
