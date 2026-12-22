<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Licensing\Domain\LicencePayload;

final class CheckResult
{
    public function __construct(public readonly string $token, public readonly LicencePayload $payload, public readonly int $companyId = 0)
    {
    }
}
