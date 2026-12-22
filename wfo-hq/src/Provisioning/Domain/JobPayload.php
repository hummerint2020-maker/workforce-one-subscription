<?php

namespace WfoHq\Provisioning\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * The data a create job gives the agent, checked by the same rules the agent applies (so HQ never queues a job the
 * agent would refuse). Data only: never a command, a path or a script.
 */
final class JobPayload
{
    /** @return array{slug: string, name: string, admin_email: string, plan_code: string} */
    public static function forCreate(string $slug, string $name, string $email, string $planCode): array
    {
        if (!preg_match('/^[a-z][a-z0-9-]{1,27}$/D', $slug) || str_ends_with($slug, '-') || str_contains($slug, '--')) {
            throw new DomainError('provisioning.slug_invalid', 'The company slug does not fit the server rule (2-28 lowercase letters, digits and single dashes).');
        }
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) === 1 || str_starts_with($name, '-')) {
            throw new DomainError('provisioning.name_invalid', 'For the server, the company name must be 1-100 characters with no line breaks or control characters. Change the name first.');
        }
        if (!self::plainEmail($email)) {
            throw new DomainError('provisioning.email_invalid', 'The company email is not one the server accepts. Change it first.');
        }
        if (!preg_match('/^[a-z0-9_-]{1,32}$/D', $planCode)) {
            throw new DomainError('provisioning.plan_invalid', 'The plan code is not one the server accepts.');
        }
        return ['slug' => $slug, 'name' => $name, 'admin_email' => $email, 'plan_code' => $planCode];
    }

    /** @return array{slug: string} an invite job carries the site's slug only; the agent finds the company admin there */
    public static function forInvite(string $slug): array
    {
        if (!preg_match('/^[a-z][a-z0-9-]{1,27}$/D', $slug) || str_ends_with($slug, '-') || str_contains($slug, '--')) {
            throw new DomainError('provisioning.slug_invalid', 'The company slug does not fit the server rule (2-28 lowercase letters, digits and single dashes).');
        }
        return ['slug' => $slug];
    }

    /**
     * A plain address only, the rule the agent and new_company.sh apply: the address reaches WP-CLI as an argument,
     * where anything starting with "-" or holding shell-like characters (which FILTER_VALIDATE_EMAIL allows) must
     * never get through.
     */
    public static function plainEmail(string $email): bool
    {
        return strlen($email) <= 190
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._%+-]{0,63}@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.[A-Za-z]{2,24}$/D', $email) === 1;
    }

    /** The site address an agent reports: https, the company's own host under its slug. */
    public static function siteUrlFits(string $url, string $slug, string $baseDomain): bool
    {
        if (strlen($url) > 255 || !str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }
        return $baseDomain !== '' ? $host === $slug . '.' . strtolower($baseDomain) : str_starts_with($host, $slug . '.');
    }

    /**
     * The site address in one form (https://host, lower case), or null when it does not fit: only "/" or nothing
     * after the host, so the address the licence binds to is the site itself.
     */
    public static function normaliseSiteUrl(string $url, string $slug, string $baseDomain): ?string
    {
        if (!self::siteUrlFits($url, $slug, $baseDomain)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        return 'https://' . strtolower((string) ($parts['host'] ?? ''));
    }

    /** One fixed form of a result, so a repeat can be told from a different answer. */
    public static function resultHash(string $code, string $failedStep, string $siteUrl): string
    {
        return hash('sha256', $code . '|' . $failedStep . '|' . $siteUrl);
    }
}
