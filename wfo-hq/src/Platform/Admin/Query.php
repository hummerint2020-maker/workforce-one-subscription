<?php

namespace WfoHq\Platform\Admin;

/**
 * Read-only values from the page URL (which page, which row, which filter). Never used to change anything:
 * changes go through POST and AdminAction::guard().
 */
final class Query
{
    public static function int(string $name): int
    {
        return isset($_GET[$name]) ? absint(wp_unslash($_GET[$name])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
    }

    public static function key(string $name): string
    {
        return isset($_GET[$name]) ? sanitize_key(wp_unslash($_GET[$name])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
    }

    public static function text(string $name): string
    {
        return isset($_GET[$name]) ? sanitize_text_field(wp_unslash($_GET[$name])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
    }

    /** @param array<string, int|string> $args */
    public static function page(string $slug, array $args = []): string
    {
        return add_query_arg(array_merge(['page' => $slug], $args), admin_url('admin.php'));
    }
}
