<?php

declare(strict_types=1);

use AgusSuroyo\Async\Internal\Channel;

class ChannelTest extends \PHPUnit\Framework\TestCase
{
    public function testPairTransfersScalarValue(): void
    {
        [$a, $b] = Channel::pair();

        $a->send(42);
        $this->assertSame(42, $b->receive());

        $a->close();
        $b->close();
    }

    public function testPairTransfersArrayValue(): void
    {
        [$a, $b] = Channel::pair();

        $payload = ['name' => 'alice', 'tags' => ['x', 'y'], 'n' => 7];
        $a->send($payload);
        $this->assertSame($payload, $b->receive());

        $a->close();
        $b->close();
    }

    public function testPairTransfersObjectValue(): void
    {
        [$a, $b] = Channel::pair();

        $payload = new \ArrayObject(['k' => 'v']);
        $a->send($payload);
        $received = $b->receive();
        $this->assertInstanceOf(\ArrayObject::class, $received);
        $this->assertSame('v', $received['k']);

        $a->close();
        $b->close();
    }

    public function testReceiveReturnsNullOnCleanEof(): void
    {
        [$a, $b] = Channel::pair();
        $a->close();
        $this->assertNull($b->receive(), 'Clean EOF must surface as null');
        $b->close();
    }

    public function testTransfersMultiKilobytePayload(): void
    {
        [$a, $b] = Channel::pair();

        // 32 KB fits comfortably in every reasonable Unix-socket send buffer
        // so a same-process send/receive doesn't deadlock; still large enough
        // that fread/fwrite chunking is exercised on at least some hosts.
        $payload = str_repeat('x', 32_000);
        $a->send($payload);
        $this->assertSame($payload, $b->receive());

        $a->close();
        $b->close();
    }
}
