<?php

namespace WfoHq\Billing\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * The reference of a payment (the transfer or InstaPay number). Normalised, so the same reference typed two ways is
 * still one payment: trimmed, Arabic-Indic digits to ASCII, spaces collapsed, upper case.
 */
final class SourceRef
{
    private const RESERVED = ['OUT:', 'IN:', 'REFUND:'];

    public static function normalise(string $text): string
    {
        $text = strtr(trim($text), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        $text = strtoupper((string) preg_replace('/\s+/u', ' ', $text));
        if (!preg_match('/^[A-Z0-9][A-Z0-9 ._:\/-]{0,99}$/', $text)) {
            throw new DomainError('payment.ref_invalid', 'Write the payment reference from the bank or InstaPay (letters, digits, spaces and . _ : / -, up to 100).');
        }
        foreach (self::RESERVED as $prefix) {
            if (str_starts_with($text, $prefix)) {
                throw new DomainError('payment.ref_invalid', 'That reference starts with a word HQ keeps for itself; write the bank\'s reference.');
            }
        }
        return $text;
    }
}
