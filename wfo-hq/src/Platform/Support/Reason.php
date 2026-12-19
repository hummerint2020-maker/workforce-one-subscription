<?php

namespace WfoHq\Platform\Support;

use WfoHq\Platform\Errors\DomainError;

/**
 * Every manual change to a status, a version or an exception carries a reason for the audit log.
 */
final class Reason
{
    public static function check(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            throw new DomainError('reason.required', 'Write a reason (3 to 255 characters).');
        }
        return $reason;
    }
}
