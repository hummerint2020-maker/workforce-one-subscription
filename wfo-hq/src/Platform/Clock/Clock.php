<?php

namespace WfoHq\Platform\Clock;

/**
 * The current time, always in UTC. Services take it from here, never from time() or new DateTimeImmutable().
 */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
