<?php

declare(strict_types=1);

namespace AgusSuroyo\Async\Internal;

/**
 * Length-prefixed message channel over a Unix socket pair.
 *
 * Wire format: 4-byte big-endian length, then `serialize()` payload.
 * Length-prefixing avoids partial-read footguns when payloads exceed
 * the pipe buffer or the OS hands us short reads.
 *
 * @internal
 */
class Channel
{
    /** @var resource */
    private $stream;

    /**
     * @param resource $stream
     */
    public function __construct($stream)
    {
        $this->stream = $stream;
    }

    /**
     * @return array{0: self, 1: self}
     */
    public static function pair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            throw new \RuntimeException('Failed to create socket pair for Channel');
        }
        return [new self($pair[0]), new self($pair[1])];
    }

    /**
     * @return resource
     */
    public function stream()
    {
        return $this->stream;
    }

    /**
     * @param mixed $payload
     */
    public function send($payload): void
    {
        $data = serialize($payload);
        $framed = pack('N', strlen($data)) . $data;
        $written = 0;
        $total = strlen($framed);
        while ($written < $total) {
            $n = fwrite($this->stream, substr($framed, $written));
            if ($n === false || $n === 0) {
                throw new \RuntimeException('Failed to write to Channel');
            }
            $written += $n;
        }
        fflush($this->stream);
    }

    /**
     * @return mixed Returns null on clean EOF before any byte was read.
     */
    public function receive()
    {
        $header = $this->readExact(4);
        if ($header === null) {
            return null;
        }
        /** @var array{1: int} $unpacked */
        $unpacked = unpack('N', $header);
        $len = $unpacked[1];
        $body = $this->readExact($len);
        if ($body === null) {
            throw new \RuntimeException('Channel closed mid-message (header without body)');
        }
        return unserialize($body);
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    private function readExact(int $n): ?string
    {
        if ($n <= 0) {
            return '';
        }
        $buf = '';
        while (strlen($buf) < $n) {
            $remaining = $n - strlen($buf);
            // Loop guard guarantees $remaining >= 1; assert reassures phpstan.
            assert($remaining >= 1);
            $chunk = fread($this->stream, $remaining);
            if ($chunk === false) {
                throw new \RuntimeException('Failed to read from Channel');
            }
            if ($chunk === '') {
                if (feof($this->stream)) {
                    if ($buf === '') {
                        return null;
                    }
                    throw new \RuntimeException('Channel closed mid-message');
                }
                continue;
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
