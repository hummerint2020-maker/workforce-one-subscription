<?php

namespace WfoHq\Platform\Admin;

use WfoHq\Platform\Money\Minor;

/**
 * The fields of a POST whose capability and nonce AdminAction::guard() already checked.
 * Every reader unslashes and sanitizes; the domain then validates the value again.
 */
final class Input
{
    /** @param array<string, mixed> $post */
    public function __construct(private readonly array $post)
    {
    }

    public static function fromRequest(): self
    {
        return new self(wp_unslash($_POST)); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in AdminAction::guard(); each field is sanitized by its reader.
    }

    public function text(string $name): string
    {
        $value = $this->post[$name] ?? '';
        return is_scalar($value) ? sanitize_text_field((string) $value) : '';
    }

    public function textarea(string $name): string
    {
        $value = $this->post[$name] ?? '';
        return is_scalar($value) ? sanitize_textarea_field((string) $value) : '';
    }

    public function email(string $name): string
    {
        return sanitize_email($this->text($name));
    }

    public function url(string $name): string
    {
        $value = $this->text($name);
        return $value === '' ? '' : esc_url_raw($value, ['https']);
    }

    public function int(string $name): int
    {
        $value = $this->text($name);
        return preg_match('/^-?\d{1,18}$/', $value) ? (int) $value : 0;
    }

    public function bool(string $name): bool
    {
        return $this->text($name) === '1';
    }

    /** @param list<string> $allowed */
    public function choice(string $name, array $allowed): string
    {
        $value = $this->text($name);
        return in_array($value, $allowed, true) ? $value : '';
    }

    /** Money typed in pounds ("150.50") → minor units; throws DomainError when invalid. */
    public function minor(string $name): int
    {
        return Minor::parse($this->text($name));
    }

    public function localDateTime(string $name): ?\DateTimeImmutable
    {
        return Time::localToUtc($this->text($name));
    }

    /** @return list<string> the checked boxes of name[] */
    public function checked(string $name): array
    {
        $values = $this->post[$name] ?? [];
        if (!is_array($values)) {
            return [];
        }
        $out = [];
        foreach ($values as $value) {
            if (is_scalar($value)) {
                $out[] = sanitize_key((string) $value);
            }
        }
        return $out;
    }

    /** The submitted text fields, to refill the form after an error. @return array<string, string> */
    public function old(): array
    {
        $old = [];
        foreach ($this->post as $key => $value) {
            if (is_string($key) && is_scalar($value) && !str_starts_with($key, '_wp')) {
                $old[$key] = sanitize_textarea_field((string) $value);
            }
        }
        return $old;
    }
}
