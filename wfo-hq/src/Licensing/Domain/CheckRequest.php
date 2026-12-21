<?php

namespace WfoHq\Licensing\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * The body of a licence check, validated. wp and php are checked but not kept.
 */
final class CheckRequest
{
    public const MAX_COUNT = 1000000;

    /** mode_applied may also be none: the site has never applied a licence. */
    public const APPLIED = ['full', 'limited', 'blocked', 'setup', 'none'];

    private function __construct(
        public readonly string $site,
        public readonly string $nonce,
        public readonly string $pluginVersion,
        public readonly int $employees,
        public readonly int $dailyWorkers,
        public readonly string $modeApplied,
    ) {
    }

    /** @param array<array-key, mixed> $body */
    public static function fromArray(array $body): self
    {
        $site = SiteHost::normalize(self::string($body, 'site', 253));
        if ($site === null) {
            throw self::invalid('site');
        }
        $nonce = self::string($body, 'nonce', 22);
        $nonceBytes = Base64Url::decode($nonce);
        if ($nonceBytes === null || strlen($nonceBytes) !== 16) {
            throw self::invalid('nonce');
        }
        $version = self::string($body, 'plugin_version', 40);
        if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,4}(?:[-+][0-9A-Za-z.-]{1,20})?$/D', $version)) {
            throw self::invalid('plugin_version');
        }
        foreach (['wp', 'php'] as $name) {
            if (array_key_exists($name, $body) && (!is_string($body[$name]) || !preg_match('/^\d{1,2}\.\d{1,2}(?:\.\d{1,3})?(?:[-+.~][0-9A-Za-z.~-]{1,30})?$/D', $body[$name]))) {
                throw self::invalid($name);
            }
        }
        $applied = self::string($body, 'mode_applied', 8);
        if (!in_array($applied, self::APPLIED, true)) {
            throw self::invalid('mode_applied');
        }
        return new self($site, $nonce, $version, self::count($body, 'employees'), self::count($body, 'daily_workers'), $applied);
    }

    /** @param array<array-key, mixed> $body */
    private static function string(array $body, string $name, int $max): string
    {
        $value = $body[$name] ?? null;
        if (!is_string($value) || $value === '' || strlen($value) > $max) {
            throw self::invalid($name);
        }
        return $value;
    }

    /** @param array<array-key, mixed> $body */
    private static function count(array $body, string $name): int
    {
        $value = $body[$name] ?? null;
        if (!is_int($value) || $value < 0 || $value > self::MAX_COUNT) {
            throw self::invalid($name);
        }
        return $value;
    }

    private static function invalid(string $field): DomainError
    {
        return new DomainError('licence.request_invalid', 'Missing or invalid field: ' . $field);
    }
}
