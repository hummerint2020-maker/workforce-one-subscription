<?php

namespace WfoHq\Licensing\Domain;

/**
 * A site's host name as HQ compares it: lower case, no trailing dot, no port, no "www." removal (it is a different host).
 */
final class SiteHost
{
    public static function normalize(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '' || strlen($host) > 253 || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host)) {
            return null;
        }
        return $host;
    }

    /** The host of an https:// address, or null. */
    public static function fromUrl(string $url): ?string
    {
        if ($url === '' || !str_starts_with(strtolower($url), 'https://')) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? self::normalize($host) : null;
    }
}
