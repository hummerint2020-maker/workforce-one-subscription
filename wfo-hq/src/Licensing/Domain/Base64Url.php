<?php

namespace WfoHq\Licensing\Domain;

/**
 * base64url without padding (RFC 4648 §5). Decoding is strict: only the alphabet, no padding, and the text must be
 * the one canonical encoding of the bytes, so a changed last character never decodes to the same bytes.
 */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** The bytes, or null when $text is not canonical base64url. */
    public static function decode(string $text): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $text) || strlen($text) % 4 === 1) {
            return null;
        }
        $padded = strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4);
        $bytes = base64_decode($padded, true);
        if ($bytes === false || self::encode($bytes) !== $text) {
            return null;
        }
        return $bytes;
    }
}
