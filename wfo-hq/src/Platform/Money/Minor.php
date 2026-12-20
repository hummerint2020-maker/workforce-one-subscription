<?php

namespace WfoHq\Platform\Money;

use WfoHq\Platform\Errors\DomainError;

/**
 * Money as an integer of minor units (piastres): never a float.
 */
final class Minor
{
    /** "150.5" or "150.50" → 15050. Up to 9 digits before the point and 2 after. */
    public static function parse(string $text): int
    {
        $text = trim($text);
        if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $text, $m)) {
            throw new DomainError('money.invalid', 'Write the amount as a number with up to two decimals, for example 150 or 150.50.');
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    /** 15050 → "150.50". */
    public static function format(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);
        return sprintf('%s%d.%02d', $sign, intdiv($minor, 100), $minor % 100);
    }
}
