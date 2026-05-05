<?php

declare(strict_types=1);

namespace AgusSuroyo\Async;

use AgusSuroyo\Async\Contracts\ProcessManager;
use AgusSuroyo\Async\Internal\Channel;
use AgusSuroyo\Async\Utils\SystemInfo;

class Async implements ProcessManager
{
    /** @var array<int, true> Mirror of $futures' keys; preserved for reflection-based tests. */
    protected array $ids = [];

    /** @var array<int, Future> */
    protected array $futures = [];

    /** @var array<int, Channel> Parent ends keyed by child pid. */
    protected array $channels = [];

    protected int $maxProcesses;

    public function __construct(?int $maxProcesses = null)
    {
        $this->maxProcesses = $maxProcesses ?? (SystemInfo::getCpuCores() * 2);
    }

    public function max(int $maxProcesses): self
    {
        if ($maxProcesses < 1) {
            throw new \InvalidArgumentException("Maximum processes must be at least 1");
        }
        $this->maxProcesses = $maxProcesses;
        return $this;
    }

    public function run(callable $callback): Future
    {
        while (count($this->futures) >= $this->maxProcesses) {
            $this->pump();
        }

        [$parentEnd, $childEnd] = Channel::pair();
        $pid = pcntl_fork();

        if ($pid === -1) {
            $parentEnd->close();
            $childEnd->close();
            throw new \RuntimeException('Failed to fork process');
        }

        if ($pid === 0) {
            // Child: discard parent end, run callback, ship result/error, exit.
            $parentEnd->close();
            try {
                $result = call_user_func($callback);
                $childEnd->send(['ok' => $result]);
            } catch (\Throwable $e) {
                $childEnd->send(['err' => self::serializeException($e)]);
            }
            $childEnd->close();
            exit(0);
        }

        // Parent
        $childEnd->close();
        $pump = \Closure::fromCallable([$this, 'pump']);
        $future = new Future($pid, $pump);
        $this->futures[$pid] = $future;
        $this->channels[$pid] = $parentEnd;
        $this->ids[$pid] = true;

        return $future;
    }

    public function wait(): void
    {
        while (!empty($this->futures)) {
            $this->pump();
        }
    }

    /**
     * Drive child completions: one stream_select sweep across all parent
     * channels, decode any ready payloads, resolve their Futures, reap zombies.
     *
     * Public so a Future can call back into its owner from `await()`.
     */
    public function pump(): void
    {
        if (empty($this->channels)) {
            return;
        }

        $read = [];
        $streamMap = [];
        foreach ($this->channels as $pid => $channel) {
            $stream = $channel->stream();
            $read[] = $stream;
            $streamMap[(int) $stream] = $pid;
        }
        $write = null;
        $except = null;

        // 50 ms timeout: bounds latency when no children are ready, avoids busy-loop.
        $ready = @stream_select($read, $write, $except, 0, 50000);
        if ($ready === false || $ready === 0) {
            return;
        }

        foreach ($read as $stream) {
            $pid = $streamMap[(int) $stream];
            $this->resolveAndReap($pid);
        }
    }

    private function resolveAndReap(int $pid): void
    {
        $channel = $this->channels[$pid];
        $future = $this->futures[$pid];

        try {
            $payload = $channel->receive();
        } catch (\Throwable $e) {
            $future->resolveError($e);
            $this->cleanup($pid);
            return;
        }

        if (is_array($payload) && array_key_exists('ok', $payload)) {
            $future->resolveValue($payload['ok']);
        } elseif (is_array($payload) && array_key_exists('err', $payload) && is_array($payload['err'])) {
            $future->resolveError(self::deserializeException($payload['err']));
        } else {
            $future->resolveError(
                new \RuntimeException('Child closed channel without sending a result')
            );
        }

        $this->cleanup($pid);
    }

    /**
     * @return array{class: string, message: string, code: int|string, file: string, line: int, trace: string}
     */
    private static function serializeException(\Throwable $e): array
    {
        return [
            'class' => get_class($e),
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function deserializeException(array $data): \Throwable
    {
        $class = is_string($data['class'] ?? null) ? $data['class'] : '';
        $message = is_string($data['message'] ?? null) ? $data['message'] : '';
        $rawCode = $data['code'] ?? 0;
        $code = is_int($rawCode) ? $rawCode : 0;
        $file = is_string($data['file'] ?? null) ? $data['file'] : '';
        $line = is_int($data['line'] ?? null) ? $data['line'] : 0;
        $trace = is_string($data['trace'] ?? null) ? $data['trace'] : '';

        $fullMessage = sprintf("%s\n[child %s:%d]\n%s", $message, $file, $line, $trace);

        if ($class !== '' && (is_subclass_of($class, \Throwable::class) || $class === \Exception::class || $class === \Error::class)) {
            try {
                /** @var \Throwable $rebuilt */
                $rebuilt = new $class($fullMessage, $code);
                return $rebuilt;
                // @phpstan-ignore-next-line catch.neverThrown — TypeError from arity/type mismatch on dynamic constructor is real
            } catch (\Throwable $_) {
                // Constructor incompatible — fall through to generic wrapper.
            }
        }

        return new \RuntimeException(
            sprintf('[%s] %s', $class !== '' ? $class : 'Throwable', $fullMessage)
        );
    }

    private function cleanup(int $pid): void
    {
        if (isset($this->channels[$pid])) {
            $this->channels[$pid]->close();
            unset($this->channels[$pid]);
        }
        unset($this->futures[$pid], $this->ids[$pid]);
        $status = 0;
        pcntl_waitpid($pid, $status);
    }
}
