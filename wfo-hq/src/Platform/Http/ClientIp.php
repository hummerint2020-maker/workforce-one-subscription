<?php

namespace WfoHq\Platform\Http;

/** The caller's address for public endpoints: REMOTE_ADDR only (anyone can write forwarded headers). */
final class ClientIp
{
    /**
     * IPv6 addresses are grouped per /64 for rate limits.
     *
     * @return array{address: string, group: string}
     */
    public static function get(): array
    {
        $raw = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip = filter_var($raw, FILTER_VALIDATE_IP);
        if (!is_string($ip)) {
            return ['address' => '', 'group' => 'unknown'];
        }
        if (str_contains($ip, ':')) {
            $packed = inet_pton($ip);
            if ($packed === false) {
                return ['address' => $ip, 'group' => $ip];
            }
            if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
                $v4 = (string) inet_ntop(substr($packed, 12)); // ::ffff:a.b.c.d is an IPv4 client on a dual-stack socket
                return ['address' => $v4, 'group' => $v4];
            }
            return ['address' => $ip, 'group' => bin2hex(substr($packed, 0, 8)) . '::/64'];
        }
        return ['address' => $ip, 'group' => $ip];
    }

    /** A keyed hash of an address, so rate-limit buckets never hold addresses. */
    public static function digest(string $value): string
    {
        return substr(hash_hmac('sha256', $value, wp_salt('nonce')), 0, 40);
    }

    /** The Authorization header, also where some Apache setups pass it. */
    public static function authorization(\WP_REST_Request $request): string
    {
        $header = (string) $request->get_header('authorization');
        if ($header === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $header = sanitize_text_field(wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']));
        }
        return $header;
    }
}
