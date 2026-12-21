<?php

namespace WfoHq\Platform\Security;

/**
 * For tests: returns the given bytes in turn, then repeats the last one.
 */
final class FixedRandom implements Random
{
    /** @var list<string> */
    private array $queue;

    public function __construct(string ...$values)
    {
        $this->queue = array_values($values);
    }

    public function bytes(int $length): string
    {
        $next = count($this->queue) > 1 ? array_shift($this->queue) : ($this->queue[0] ?? '');
        return substr(str_pad($next, $length, "\0"), 0, $length);
    }
}
