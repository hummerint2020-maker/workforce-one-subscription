<?php

namespace WfoHq\Licensing\Application;

use WfoHq\Licensing\Domain\SigningKey;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Support\Reason;

/**
 * The register of HQ's signing keys (public halves only). The secret half is written to a file by the WP-CLI command.
 */
final class SigningKeyService
{
    public function __construct(
        private readonly SigningKeyRepository $keys,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
    ) {
    }

    /** Registers a new public key. Call it inside the caller's transaction when the key file must be removed on failure. */
    public function register(string $kid, string $publicKey): SigningKey
    {
        $kid = SigningKey::checkKid($kid);
        $publicKey = SigningKey::checkPublicKey($publicKey);
        return $this->transaction->run(function () use ($kid, $publicKey): SigningKey {
            if ($this->keys->find($kid) !== null) {
                throw new DomainError('signing_key.exists', 'The key id ' . $kid . ' is already used.');
            }
            foreach ($this->keys->all() as $existing) {
                if ($existing->publicKey === $publicKey) {
                    throw new DomainError('signing_key.exists', 'That public key is already registered as ' . $existing->kid . '.');
                }
            }
            $now = $this->clock->now();
            $this->keys->insert($kid, $publicKey, $now);
            $this->audit->record('signing_key.created', 'signing_key', $kid, ['kid' => $kid, 'fingerprint' => SigningKey::fingerprintOf($publicKey)]);
            return new SigningKey($kid, $publicKey, $now, null);
        });
    }

    /**
     * Stops trusting a key for signing. Refused for the key HQ signs with now ($currentKid).
     */
    public function retire(string $kid, string $reason, ?string $currentKid): void
    {
        $reason = Reason::check($reason);
        $this->transaction->run(function () use ($kid, $reason, $currentKid): void {
            $key = $this->keys->find($kid);
            if ($key === null) {
                throw new DomainError('signing_key.not_found', 'No key with the id ' . $kid . '.');
            }
            if ($key->isRetired()) {
                throw new DomainError('signing_key.retired', 'The key ' . $kid . ' is already retired.');
            }
            if ($currentKid === $kid) {
                throw new DomainError('signing_key.in_use', 'HQ signs with ' . $kid . ' now: point WFOHQ_SIGNING_KEY_FILE at a newer key first.');
            }
            $this->keys->retire($kid, $this->clock->now());
            $this->audit->record('signing_key.retired', 'signing_key', $kid, ['kid' => $kid, 'fingerprint' => $key->fingerprint(), 'reason' => $reason]);
        });
    }

    public function find(string $kid): ?SigningKey
    {
        return $this->keys->find($kid);
    }

    /** @return list<SigningKey> */
    public function all(): array
    {
        return $this->keys->all();
    }

    /** The default id for a new key: the year and the next free letter (2026a, 2026b…). */
    public function nextKid(): string
    {
        $year = $this->clock->now()->format('Y');
        $used = array_map(static fn (SigningKey $k): string => $k->kid, $this->keys->all());
        foreach (range('a', 'z') as $letter) {
            if (!in_array($year . $letter, $used, true)) {
                return $year . $letter;
            }
        }
        throw new DomainError('signing_key.no_free_id', 'No free key id for ' . $year . '; pass --kid.');
    }
}
