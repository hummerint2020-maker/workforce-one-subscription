<?php

namespace WfoHq\Licensing\Application;

/**
 * HQ cannot sign right now (no key file, wrong permissions, retired kid…). $reason is a stable code, never the key.
 */
final class SigningUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
