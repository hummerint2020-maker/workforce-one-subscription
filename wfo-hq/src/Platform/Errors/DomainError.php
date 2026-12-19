<?php

namespace WfoHq\Platform\Errors;

/**
 * A business rule was broken. $errorCode is stable (screens and REST map it); the message is for people.
 */
class DomainError extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}
