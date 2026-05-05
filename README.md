# agussuroyo/async

![CI](https://github.com/agussuroyo/async/actions/workflows/ci.yml/badge.svg?branch=master)

Run PHP work in parallel by forking child processes. Each task returns a `Future` that resolves to the callback's return value — or rethrows its exception in the parent.

## Requirements

- PHP 7.4 – 8.4
- `pcntl` extension

`pcntl` is unavailable on native Windows and disabled in most non-CLI SAPIs (php-fpm, mod_php). This library is for CLI scripts and long-running daemons.

## Install

```sh
composer require agussuroyo/async
```

## Quick start

```php
use AgusSuroyo\Async\Async;

$async = new Async();

$future = $async->run(function () {
    return fetchPrice('SKU-1');
});

$price = $future->await(); // blocks until the child finishes
```

## Concurrent fan-out

```php
$async = new Async();

$futures = [];
foreach ($skus as $sku) {
    $futures[$sku] = $async->run(function () use ($sku) {
        return fetchPrice($sku);
    });
}

$prices = array_map(function ($f) { return $f->await(); }, $futures);
```

Children run in parallel up to the concurrency limit. Their `await()` order doesn't matter — each future resolves whenever its child finishes.

## Errors propagate

```php
$future = $async->run(function () {
    throw new \RuntimeException('boom');
});

try {
    $future->await();
} catch (\RuntimeException $e) {
    // 'boom' — child file/line/trace are appended to the message
}
```

If the original exception class's constructor isn't `(string $message, int $code)`-compatible, the parent rethrows as `RuntimeException` with the original class name embedded in the message. The child stack trace is preserved either way.

## Concurrency limit

Default is `CPU cores × 2`. Override at construction or at runtime:

```php
$async = new Async(4);  // at most 4 children at once
$async->max(8);         // change later
```

When the limit is reached, `run()` blocks until a slot frees up.

## Fire-and-wait

If you don't need individual return values, ignore the futures and call `wait()`:

```php
foreach ($items as $item) {
    $async->run(function () use ($item) {
        process($item);
    });
}
$async->wait(); // blocks until every scheduled child has finished
```

## Caveats

- **Return values must be `serialize()`-safe.** They cross the fork via a Unix socket pipe. Resources (PDO connections, sockets, file handles) can't ride the channel — return scalars, arrays, or value objects.
- **No shared state across children.** Each fork gets a copy-on-write snapshot of the parent's memory; mutations in the child stay in the child.
- **No event-loop integration.** This is a cooperative scheduler that pumps inside `wait()` and `Future::await()`. Use a dedicated event loop (Revolt/Amp/ReactPHP) if you need async I/O.

## Testing

```sh
docker compose up -d
docker compose exec php composer test
docker compose exec php composer analyse
```

## License

MIT.
