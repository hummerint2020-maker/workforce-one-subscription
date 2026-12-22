<?php

namespace WfoHq\Provisioning\Domain;

/**
 * An agent's token: "wfoa_" and 43 base64url characters (32 random bytes). HQ keeps its SHA-256 and its first 13
 * characters ("wfoa_" and 8) to recognise it on screen.
 */
final class AgentTokenKey
{
    public const BYTES = 32;
    private const PREFIX = 'wfoa_';

    private function __construct(private readonly string $plain)
    {
    }

    public static function fromBytes(string $bytes): self
    {
        if (strlen($bytes) !== self::BYTES) {
            throw new \InvalidArgumentException('An agent token is 32 bytes.');
        }
        return new self(self::PREFIX . rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='));
    }

    public static function parseBearer(string $header): ?self
    {
        if (!preg_match('/^Bearer (wfoa_[A-Za-z0-9_-]{43})$/D', $header, $m)) {
            return null;
        }
        return new self($m[1]);
    }

    /** Show it once; never store or log it. */
    public function plain(): string
    {
        return $this->plain;
    }

    public function hash(): string
    {
        return hash('sha256', $this->plain);
    }

    public function prefix(): string
    {
        return substr($this->plain, 0, 13);
    }
}
