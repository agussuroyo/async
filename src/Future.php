<?php

declare(strict_types=1);

namespace AgusSuroyo\Async;

/**
 * Pending result of a forked task.
 *
 * `await()` blocks until the future resolves, invoking the pump callback
 * supplied by its owner (typically `Async`) on each iteration. Returns the
 * resolved value, or rethrows the resolved error.
 *
 * Resolution itself (`resolveValue`/`resolveError`) is the owner's
 * responsibility — these methods are part of the internal contract and
 * should not be called by application code.
 */
class Future
{
    private int $pid;

    /** @var callable():void */
    private $pump;

    private bool $done = false;

    /** @var mixed */
    private $value;

    private ?\Throwable $error = null;

    /**
     * @param callable():void $pump Invoked while await() waits; must
     *                              eventually call resolveValue/Error
     *                              on this future or progress will stall.
     */
    public function __construct(int $pid, callable $pump)
    {
        $this->pid = $pid;
        $this->pump = $pump;
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    /**
     * @return mixed
     */
    public function await()
    {
        while (!$this->done) {
            ($this->pump)();
        }
        if ($this->error !== null) {
            throw $this->error;
        }
        return $this->value;
    }

    /**
     * @internal
     * @param mixed $value
     */
    public function resolveValue($value): void
    {
        if ($this->done) {
            return;
        }
        $this->value = $value;
        $this->done = true;
    }

    /**
     * @internal
     */
    public function resolveError(\Throwable $error): void
    {
        if ($this->done) {
            return;
        }
        $this->error = $error;
        $this->done = true;
    }
}
