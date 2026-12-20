<?php

namespace WfoHq\Plans\Domain;

use WfoHq\Platform\Errors\DomainError;

final class PlanCode
{
    public static function check(string $code): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $code)) {
            throw new DomainError('plan.code_invalid', 'The plan code is 2 to 32 lowercase letters, digits or _ and starts with a letter.');
        }
        return $code;
    }
}
