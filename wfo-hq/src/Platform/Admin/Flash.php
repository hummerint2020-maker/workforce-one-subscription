<?php

namespace WfoHq\Platform\Admin;

/**
 * One notice (and the submitted form, after an error) carried across the redirect, per user, for a minute.
 */
final class Flash
{
    private static function key(): string
    {
        return 'wfohq_flash_' . get_current_user_id();
    }

    /** @param array<string, string> $old */
    public static function set(string $type, string $message, array $old = []): void
    {
        set_transient(self::key(), ['type' => $type, 'message' => $message, 'old' => $old], 60);
    }

    /** @return array{type: string, message: string, old: array<string, string>}|null */
    public static function take(): ?array
    {
        $flash = get_transient(self::key());
        if (!is_array($flash)) {
            return null;
        }
        delete_transient(self::key());
        return [
            'type'    => (string) ($flash['type'] ?? 'info'),
            'message' => (string) ($flash['message'] ?? ''),
            'old'     => self::strings($flash['old'] ?? null),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function strings(mixed $values): array
    {
        $out = [];
        if (is_array($values)) {
            foreach ($values as $key => $value) {
                if (is_scalar($value)) {
                    $out[(string) $key] = (string) $value;
                }
            }
        }
        return $out;
    }

    /**
     * Prints the notice and returns the old form input.
     * @return array<string, string>
     */
    public static function render(): array
    {
        $flash = self::take();
        if ($flash === null) {
            return [];
        }
        $class = $flash['type'] === 'success' ? 'notice-success' : 'notice-error';
        printf('<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr($class), esc_html($flash['message']));
        return $flash['old'];
    }
}
