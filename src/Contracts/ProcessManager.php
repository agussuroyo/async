<?php

declare(strict_types=1);

namespace AgusSuroyo\Async\Contracts;

use AgusSuroyo\Async\Future;

interface ProcessManager
{
    /**
     * Schedule the callback for execution and return a Future that will
     * resolve to its return value (or rethrow its exception on `await()`).
     */
    public function run(callable $callback): Future;

    /**
     * Block until every previously-scheduled task has resolved.
     */
    public function wait(): void;
}
