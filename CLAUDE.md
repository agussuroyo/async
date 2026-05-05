# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

`agussuroyo/async` — a small PHP library that manages parallel work by forking child processes with `pcntl_fork`. Public API lives under the `AgusSuroyo\Async\` PSR-4 namespace mapped to `src/`.

## Common commands

Run inside the Docker container (the host does not need PHP installed):

```sh
docker compose up -d                    # start the async-php container (one-time / after rebuild)
docker compose exec php composer test           # run PHPUnit suite
docker compose exec php composer test-with-coverage   # HTML coverage to coverage-report/ (requires Xdebug, already enabled in image)
docker compose exec php composer analyse        # phpstan over src/
docker compose exec php vendor/bin/phpunit --filter testProcessCleanup   # run a single test
```

The container builds against `PHP_VERSION=7.4` by default (`docker-compose.yml`); change the build arg to test against another version locally — CI runs the matrix 7.4 / 8.0 / 8.1 / 8.2 / 8.3 / 8.4 (`.github/workflows/ci.yml`).

`composer test` and `composer analyse` are the two gates CI enforces; both must pass before the deploy job runs. PHPStan is configured for level 8 via `phpstan.neon`.

## Test setup gotcha

`tests/Unit/AsyncTest::testAbleToPutFileWithoutWaiting` writes to `storages/<n>.txt`. The directory is gitignored, so it must exist before the suite runs — CI creates it via `mkdir -p storages`. If you see that test fail locally with a missing-directory error, create `storages/` first.

## Architecture

- **`src/Contracts/ProcessManager.php`** — the public contract: `run(callable): Future` and `wait()`. New implementations (e.g. a non-forking fallback for Windows / php-fpm) should target this interface.
- **`src/Async.php`** — the concrete fork-based implementation. Each `run()` opens a `Channel` socket pair, forks, runs the callback in the child, and ships either `['ok' => $value]` or `['err' => $serializedThrowable]` back to the parent. The parent's `pump()` uses `stream_select` (50 ms timeout) to multiplex reads across all live children, decoding one payload per ready stream and resolving the matching `Future`. Default concurrency is `SystemInfo::getCpuCores() * 2`; override via constructor or `max()`.
- **`src/Future.php`** — pending result of one `run()` call. `await()` blocks while invoking the pump callback supplied by `Async`, then returns the resolved value or rethrows the resolved error. `resolveValue` / `resolveError` are part of the internal contract — `Async` is the only thing that should call them.
- **`src/Internal/Channel.php`** — Unix-socket IPC with 4-byte big-endian length-prefixed `serialize()` framing. `readExact()` loops until N bytes or surfaces clean EOF as null / mid-message close as a throw.
- **`src/Utils/SystemInfo.php`** — OS-aware CPU detection (`nproc` on POSIX, `wmic` on Windows). Returns `max(1, …)` so the throttle never collapses to zero.

### Forking and IPC implications

- Code after `pcntl_fork()` runs in **both** processes; the child branch must `exit` (it does, after sending its result) or it would continue executing the parent's scheduling loop.
- Return values cross the fork via the per-task `Channel`. There is **no** event-loop integration; the cooperative pump runs inside `wait()` and `Future::await()`.
- Exceptions thrown inside the callback are caught in the child, serialized as plain scalars (`class/message/code/file/line/trace`), and reconstructed best-effort in the parent. If the original class's constructor isn't `(string $msg, int $code)`-compatible, the exception is wrapped as `RuntimeException`. Original child file/line/trace are appended to the message.
- The result payload must be `serialize()`-safe. PDO connections, socket resources, etc., cannot cross the channel — return scalars/arrays/value objects only.

## Commit conventions

- Use Conventional Commits (`feat:`, `fix:`, `chore:`, `feat!:` for breaking, …) — semantic-release parses them.
- **Do not** add Claude session URLs, `Co-authored-by:` trailers, or any AI-attribution lines to commit messages. Plain Conventional Commits only.

## Release flow

`master` is release-managed by `semantic-release` (`.releaserc`, deploy job in `ci.yml`). Commits merged to `master` are parsed by `@semantic-release/commit-analyzer`, so use Conventional Commits (`feat:`, `fix:`, `chore:`, …) when you want a release to be cut. Note `composer.json` also pins a `version` field — semantic-release publishes GitHub releases but does not edit that file, so bump it manually if a consumer relies on it.
