# Changelog — waffle-commons/runtime

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Security
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-A10-01 (MEDIUM, runtime).
- S-A03-04 (LOW, runtime).
- Second audit, S-A09-01 (MEDIUM, runtime).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Deprecated
- `Exception\ValidationException`, runtime's copy of the framework's validation failure: throw utils' `Waffle\Commons\Utils\Exception\ValidationException` (the audit classes now do) and catch contracts' `ValidationExceptionInterface`. Removed in 1.0.0-RC1 (D-101).
- `ProcessAuditRunner::openProcess()`, since 0.1.0-beta8 with the native `#[\Deprecated]` attribute, removed in 1.0.0-RC1: PHP cannot declare its `resource|false` return. Override `startProcess()` instead; the runner no longer calls it (M-kernel-07).

### Changed
- `WaffleRuntime` reports every failure it contains to its optional logger: a `notice` for a malformed request, a `critical` entry for a request it cannot build and for a kernel that throws. A failure to build the request that is not the client's (anything but `\InvalidArgumentException`) is answered `500`, no longer `400`. Pass the application's logger as the third constructor argument: without it these failures leave no trace.
- `WaffleRuntime` catches a throw from the response emitter or from `terminate()`, reports it through a new optional PSR-3 `LoggerInterface` constructor parameter, and keeps serving; `terminate()` still runs after a failed emit. A failed `reset()` still propagates and ends the worker (D-140, the `RuntimeInterface` failure rules).
- `IgorAuditConfig` and `ProcessAuditRunner` throw utils' `ValidationException` (code 422, as before) instead of runtime's deprecated copy (D-101).
- Requires `psr/log` ^3.0 and `waffle-commons/utils`.
- `ProcessAuditRunner` starts its process through a new typed `startProcess()` seam returning an `AuditProcess`, which streams the output as lines; a run now has a deadline (`timeoutSeconds`, default 900 s) and reports exit code 124 when it is stopped (M-kernel-07, M-kernel-11).
- `ProcessAuditRunner` opens its process with `proc_open` directly and no longer calls `openProcess()`; its stdio spec comes from a typed protected `descriptors()` seam (M-kernel-07).
- `WaffleRuntime` declares its two collaborators as promoted `readonly` constructor properties (M-kernel-06); its constructor signature is unchanged.
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.

### Fixed
- `ProcessAuditRunner` ends a run within about two seconds of its deadline, whatever the script does with the stop signal: a script that caught it and went on, as `igor.sh` did while its auditor hung, kept the caller waiting for as long as it ran.
- `AuditProcess::pump()` keeps reading when a poll of the child's output fails (a signal interrupted it, or the pipes cannot be watched): it lost the rest of the output, and the run then waited for the child past its deadline (M-kernel-04).
- **The client no longer waits for the post-response work under FrankenPHP.** FrankenPHP sends a response when
  the request's handler returns, and `terminate()` ran inside the handler: a request that deferred tasks
  (`waffle-commons/async`) answered only once every one of them had run. The runtime now calls
  `frankenphp_finish_request()` between emit and `terminate()`, after a failed emit too. Found by SPK-01's check on
  the workspace production image: a request deferring about half a second of work answered in about half a second,
  and in a few milliseconds with the fix (on the laptop: a function check, not a measurement).

## [0.1.0-beta7] — 2026-11

**Theme: worker-mode detection on every FrankenPHP version.**

### Fixed
- **Worker-mode detection works in FrankenPHP classic mode and on every FrankenPHP version.**
  - Classic mode used to fail every request with HTTP 500: the runtime called `frankenphp_handle_request()`
    whenever the function existed. It now detects worker mode and, outside it, serves exactly one request.
  - The detection reads the `FRANKENPHP_WORKER` process variable first. On FrankenPHP versions that do not
    export it (measured: 1.12.2), that alone left every worker in a restart loop, each one serving a bogus
    boot-time request and exiting. When the variable is absent, the first `frankenphp_handle_request()` call
    now settles the mode: FrankenPHP serves a request in worker mode, and refuses with a `RuntimeException`
    before touching the handler in classic mode. A handler failure during that call still propagates, and a
    shutdown before the first request serves nothing.
  - Verified on real FrankenPHP 1.12.2 and 1.12.7, in worker and classic mode.

### Documentation
- The README's loop contract now states that `$kernel->reset()` runs after every request, in the handler's
  `finally`, rather than when the loop exits.

## [0.1.0-beta6] — 2026-09

**Theme: documentation.**

### Documentation
- The README now links into the central Diátaxis documentation tree (DOC-02).

## [0.1.0-beta5] — 2026-07-08

**Theme: static-analysis hardening.**

### Changed
- Enabled the Mago `cyclomatic-complexity` linter rule (`mago.toml`) with a `threshold = 50` — it was previously `enabled = false`. Config-only change; no source modifications. Caps per-function branching complexity at the agreed ecosystem ratchet so future control-flow growth is flagged by the linter rather than a reviewer.

## [0.1.0-beta4] — 2026-06-13

**Theme: worker-mode diagnostics.**

### Added
- `Trace\ConnectionTracker` — a request-scoped, dev-only registry of open PDO/Redis/stream connections (declares `implements ConnectionTrackerInterface, ResettableInterface` directly); feeds the orphaned-connection tracer (DIAG-03).

### Changed
- Perimeter restored: `WaffleRuntime` now depends only on `contracts` — `GlobalsFactory` / `ResponseEmitter` are injected via `GlobalsFactoryInterface` / `ResponseEmitterInterface` (constructor-required) and `waffle-commons/http` is dropped from `require`; concrete wiring moves to the app bootstrap.
- Worker-safety migration to igor-php 0.7 (`#[WorkerSafe]`).

## [0.1.0-beta3] — 2026-06-07

**Theme: identity federation & stateless persistence (ecosystem wave).**

### Added
- `Waffle\Commons\Runtime\Audit\ProcessAuditRunner` — `Waffle\Commons\Contracts\Runtime\AuditRunnerInterface` adapter that runs an audit script via `proc_open` (no shell — argv array form, so none of the lint-banned `exec`/`system`/`shell_exec`/`passthru` helpers are used) and streams stdout/stderr line-by-line. Powers the `igor:audit` command (the monorepo-wide `igor.sh` memory-leak / state-mutation audit). Exposes a `protected openProcess()` seam so the start-failure path is testable.
- `Waffle\Commons\Runtime\Audit\IgorAuditConfig` — hooked value object that models the audit argv: a typed class constant (`SHELL`), a validating `set` property hook on `$scriptPath`, and asymmetric visibility (`public private(set) array $arguments`).
- `Waffle\Commons\Runtime\Exception\ValidationException` — runtime `ValidationExceptionInterface` implementation thrown by `IgorAuditConfig`'s property hook.

### Changed
- Lockstep version bump; `composer.lock` refreshed with the beta-3 dependency wave.

### Tests
- `ProcessAuditRunnerTest` and `IgorAuditConfigTest` added — cover line streaming, exit-code mapping, the missing-working-directory and start-failure branches, hook validation, and the trimmed/asymmetric properties (component line coverage ≥95%).

## [0.1.0-beta2.1] — 2026-05-30

### Changed
- Lockstep re-tag of `0.1.0-beta2` (umbrella housekeeping patch) — no source changes in this component.

## [0.1.0-beta2] — 2026-05-29

### Changed
- Lockstep version bump; `composer.lock` refreshed to align with the ecosystem-wide dependency wave.

## [0.1.0-beta1]

See the umbrella [CHANGELOG](../CHANGELOG.md#010-beta1) for the full Beta-1 narrative — `WaffleRuntime` per-process FrankenPHP worker loop with classic-SAPI fallback, ownership of `GlobalsFactory` per process (no static state hand-off).
