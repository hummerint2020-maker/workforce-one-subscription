<?php

namespace WfoHq\Provisioning\Application;

/** A refusal the agent endpoint returns as {code, message} with this HTTP status. */
final class AgentRefused extends \RuntimeException
{
    public function __construct(public readonly int $httpStatus, public readonly string $refusal, string $message)
    {
        parent::__construct($message);
    }
}
