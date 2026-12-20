<?php

namespace WfoHq\Licensing\Domain;

/**
 * A company site's licence key: 32 random bytes, shown once as 43 base64url characters.
 * HQ keeps only its SHA-256 and its first 8 characters (to recognise it on screen).
 */
final class LicenceKey
{
    public const BYTES = 32;

    private function __construct(private readonly string $bytes)
    {
    }

    public static function fromBytes(string $bytes): self
    {
        if (strlen($bytes) !== self::BYTES) {
            throw new \InvalidArgumentException('A licence key is 32 bytes.');
        }
        return new self($bytes);
    }

    /** The key from an Authorization header ("Bearer <43 characters>"), or null when it is not one. */
    public static function parseBearer(string $header): ?self
    {
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/D', $header, $m)) {
            return null;
        }
        $bytes = Base64Url::decode($m[1]);
        return $bytes !== null && strlen($bytes) === self::BYTES ? new self($bytes) : null;
    }

    /** The text the company site keeps. Show it once; never store or log it. */
    public function plain(): string
    {
        return Base64Url::encode($this->bytes);
    }

    public function hash(): string
    {
        return hash('sha256', $this->bytes);
    }

    public function prefix(): string
    {
        return substr($this->plain(), 0, 8);
    }
}
