<?php

namespace WfoHq\Companies\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * A company's slug: its subdomain, its Linux user (wfo-<slug>) and its database (wfo_<slug>).
 * Those names are capped at 32 characters, so the slug is at most 28. It never changes.
 */
final class Slug
{
    public const RESERVED = ['www', 'hq', 'admin', 'api', 'app', 'mail', 'staging', 'test'];

    public static function check(string $slug): string
    {
        if (!preg_match('/^[a-z][a-z0-9-]{1,27}$/', $slug) || str_ends_with($slug, '-') || str_contains($slug, '--')) {
            throw new DomainError('company.slug_invalid', 'The slug is 2 to 28 lowercase letters, digits and single dashes, starts with a letter and does not end with a dash.');
        }
        if (in_array($slug, self::RESERVED, true)) {
            throw new DomainError('company.slug_reserved', 'That slug is reserved; pick another.');
        }
        return $slug;
    }
}
