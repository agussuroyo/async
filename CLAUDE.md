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

`composer test` and `composer analyse` are the two gates CI enforces; both must pass before the deploy job runs.

## Test setup gotcha

`tests/Unit/AsyncTest::testAbleToPutFileWithoutWaiting` writes to `storages/<n>.txt`. The directory is gitignored, so it must exist before the suite runs — CI creates it via `mkdir -p storages`. If you see that test fail locally with a missing-directory error, create `storages/` first.

## Architecture

Three files, one responsibility each:

- **`src/Contracts/ProcessManager.php`** — the public contract: `run(callable)` and `wait()`. New implementations (e.g. a non-forking fallback) should target this interface so consumers stay decoupled from `pcntl`.
- **`src/Async.php`** — the only concrete implementation. Forks on each `run()` call, throttles by busy-waiting in `waitForChild()` (non-blocking `pcntl_waitpid` with `WNOHANG` plus a 5 ms `usleep` to avoid pegging a core), and tracks live PIDs in `$ids`. Default concurrency is `SystemInfo::getCpuCores() * 2`; override via constructor or `max()`.
- **`src/Utils/SystemInfo.php`** — OS-aware CPU detection (`nproc` on POSIX, `wmic` on Windows). Returns `max(1, …)` so the throttle never collapses to zero.

Forking implications worth keeping in mind when changing `Async::run`:

- Code after `pcntl_fork()` runs in **both** processes; the child branch must `exit` (it does, right after `call_user_func`) or it will continue executing the parent's loop.
- The parent only stores the PID; it never receives return values from the child. Any data the caller needs back has to go through a side channel (file, socket, shared memory).
- Exceptions thrown inside the callback die with the child and are invisible to the parent.

## Release flow

`master` is release-managed by `semantic-release` (`.releaserc`, deploy job in `ci.yml`). Commits merged to `master` are parsed by `@semantic-release/commit-analyzer`, so use Conventional Commits (`feat:`, `fix:`, `chore:`, …) when you want a release to be cut. Note `composer.json` also pins a `version` field — semantic-release publishes GitHub releases but does not edit that file, so bump it manually if a consumer relies on it.
