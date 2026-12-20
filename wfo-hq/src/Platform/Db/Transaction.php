<?php

namespace WfoHq\Platform\Db;

interface Transaction
{
    /**
     * Runs $work in one transaction: commit when it returns, roll back and rethrow when it throws.
     * A call inside a running transaction joins it; only the outermost call commits.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(callable $work): mixed;

    /** True while run() is executing: code that must share its caller's transaction checks this. */
    public function inTransaction(): bool;
}
