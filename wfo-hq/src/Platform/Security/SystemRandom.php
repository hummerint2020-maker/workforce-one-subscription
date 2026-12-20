<?php

namespace WfoHq\Platform\Security;

final class SystemRandom implements Random
{
    public function bytes(int $length): string
    {
        return random_bytes($length);
    }
}
