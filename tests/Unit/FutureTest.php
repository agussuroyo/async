<?php

declare(strict_types=1);

use AgusSuroyo\Async\Future;

class FutureTest extends \PHPUnit\Framework\TestCase
{
    public function testAwaitReturnsResolvedValue(): void
    {
        $future = new Future(123, function (): void {
            $this->fail('pump should not be called when already resolved');
        });
        $future->resolveValue(42);

        $this->assertTrue($future->isDone());
        $this->assertSame(42, $future->await());
    }

    public function testAwaitRethrowsResolvedError(): void
    {
        $future = new Future(123, function (): void {
            $this->fail('pump should not be called when already resolved');
        });
        $future->resolveError(new \RuntimeException('boom'));

        $this->assertTrue($future->isDone());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $future->await();
    }

    public function testAwaitInvokesPumpUntilResolved(): void
    {
        $resolved = false;
        $calls = 0;

        $future = null;
        $pump = function () use (&$future, &$calls, &$resolved): void {
            $calls++;
            if ($calls >= 3) {
                $resolved = true;
                $future->resolveValue('done');
            }
        };
        $future = new Future(123, $pump);

        $this->assertSame('done', $future->await());
        $this->assertSame(3, $calls, 'pump should run until the future resolves');
        $this->assertTrue($resolved);
    }

    public function testPidIsExposed(): void
    {
        $future = new Future(987, function (): void {});
        $this->assertSame(987, $future->pid());
    }

    public function testIsDoneFalseUntilResolved(): void
    {
        $future = new Future(1, function (): void {});
        $this->assertFalse($future->isDone());
    }
}
