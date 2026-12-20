<?php

namespace WfoHq\Licensing\Application;

/**
 * A licence check that gets no signed answer. $refusal and $httpStatus go to the caller as they are.
 */
final class CheckRefused extends \RuntimeException
{
    public function __construct(public readonly string $refusal, public readonly int $httpStatus, string $message)
    {
        parent::__construct($message);
    }
}
