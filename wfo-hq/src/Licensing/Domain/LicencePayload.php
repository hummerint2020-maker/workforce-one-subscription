<?php

namespace WfoHq\Licensing\Domain;

/**
 * What HQ signs. Field order and encoding are fixed (format v1): the company plugin and tools/verify-licence.php
 * read the same bytes.
 */
final class LicencePayload
{
    public const VERSION = 1;

    /**
     * @param array<string, int> $limits
     * @param array<string, bool> $features
     */
    public function __construct(
        public readonly string $kid,
        public readonly string $sub,
        public readonly string $site,
        public readonly string $nonce,
        public readonly Mode $mode,
        public readonly string $status,
        public readonly ?Mode $nextMode,
        public readonly ?int $nextAt,
        public readonly ?string $plan,
        public readonly ?int $planVersion,
        public readonly array $limits,
        public readonly array $features,
        public readonly ?string $periodEnd,
        public readonly int $iat,
        public readonly int $exp,
    ) {
    }

    public function toJson(): string
    {
        $data = [
            'v'            => self::VERSION,
            'kid'          => $this->kid,
            'sub'          => $this->sub,
            'site'         => $this->site,
            'nonce'        => $this->nonce,
            'mode'         => $this->mode->value,
            'status'       => $this->status,
            'next_mode'    => $this->nextMode?->value,
            'next_at'      => $this->nextAt,
            'plan'         => $this->plan,
            'plan_version' => $this->planVersion,
            'limits'       => $this->limits === [] ? new \stdClass() : $this->limits,
            'features'     => $this->features === [] ? new \stdClass() : $this->features,
            'period_end'   => $this->periodEnd,
            'iat'          => $this->iat,
            'exp'          => $this->exp,
        ];
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
