<?php

namespace WfoHq\Licensing\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * The public half of an HQ signing key, by its id (kid). The company plugin trusts a fixed list of these.
 */
final class SigningKey
{
    public const KID_PATTERN = '/^[a-z0-9]{1,16}$/D';

    public function __construct(
        public readonly string $kid,
        public readonly string $publicKey,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $retiredAt,
    ) {
    }

    public static function checkKid(string $kid): string
    {
        if (!preg_match(self::KID_PATTERN, $kid)) {
            throw new DomainError('signing_key.kid_invalid', 'A key id is 1 to 16 lower-case letters or digits.');
        }
        return $kid;
    }

    /** base64url of the 32 raw bytes. */
    public static function checkPublicKey(string $encoded): string
    {
        $raw = Base64Url::decode($encoded);
        if ($raw === null || strlen($raw) !== 32) {
            throw new DomainError('signing_key.public_key_invalid', 'A public key is 32 bytes in base64url.');
        }
        return $encoded;
    }

    /** First 16 hex characters of the SHA-256 of the raw public key: easy to compare by eye. */
    public function fingerprint(): string
    {
        return self::fingerprintOf($this->publicKey);
    }

    public static function fingerprintOf(string $encodedPublicKey): string
    {
        return substr(hash('sha256', (string) Base64Url::decode($encodedPublicKey)), 0, 16);
    }

    public function isRetired(): bool
    {
        return $this->retiredAt !== null;
    }
}
