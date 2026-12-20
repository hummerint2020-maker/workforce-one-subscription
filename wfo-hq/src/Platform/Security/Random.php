<?php

namespace WfoHq\Platform\Security;

/**
 * Cryptographic randomness. Services take it from here so tests can fix it (random_bytes() is I/O for the boundary rules).
 */
interface Random
{
    /** @param positive-int $length */
    public function bytes(int $length): string;
}
