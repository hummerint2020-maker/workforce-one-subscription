<?php

namespace WfoHq\Licensing\Application;

interface Signer
{
    /** The id of the key that signs; throws SigningUnavailable. */
    public function kid(): string;

    /** The 64-byte Ed25519 signature of $message; throws SigningUnavailable. */
    public function sign(string $message): string;
}
