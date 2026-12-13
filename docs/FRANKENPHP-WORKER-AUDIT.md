# FrankenPHP worker audit (`resetKernel = false`)

## Table of contents

- [Scope](#scope)
- [Findings](#findings)
- [Worker test](#worker-test)
- [Static analysis](#static-analysis)
- [Host rules](#host-rules)

Audited revision: 0.1.0 (pre-release, `[Unreleased]`).

## Scope

FrankenPHP worker mode with the kernel booted once, kept alive and **not reset** between requests (kernel reset false:
the `services_resetter` is not relied on). Every bundle service must give the same answer to the next request, the next
user and the next ledger.

## Findings

| Area | Finding | Status |
| --- | --- | --- |
| Services | `SplitOperations`, `SplitQueries`, `LedgerMaintenance`, the store, the write runner, the guard, the voter, the checker, the bridges and the commands are `final readonly` and hold configuration and collaborators only | ✅ |
| Pure domain | `Splitter`, `BalanceSheet`, `TransferPlanner`, the parser and the formatter are static and stateless; the DP arrays of the planner are local to the call | ✅ |
| Per-call state | `LedgerUnit` (the locked ledger and members of one write unit), `UnitWork`, `Idempotency` and views are created per call and dropped at its end | ✅ |
| Settings | Read from `SplitKitConfigProviderInterface::settings()` on every operation; no memo | ✅ |
| Actor and user | Read from the token storage on every call (`SecurityActorResolver`, `SplitKitGuard`) | ✅ |
| Access events | `SplitAccessCheckEvent` holds its grant / deny flags on the per-decision event object | ✅ |
| Entity managers | Never persisted, flushed, cleared or reset by the bundle (DBAL only; the write unit's registry holds no entity manager) | ✅ |
| Connections | A failed unit leaves no open transaction level: the runner rolls back to the entry level and closes the connection only when that rollback itself fails | ✅ |
| `exit` / `die`, statics, superglobals | None in `src/` | ✅ |

There is no memo or cache in the bundle.

## Worker test

`tests/Integration/Worker/WorkerModeTest::oneKernelServesManyRequestsWithoutLeaks`:

| Item | Value |
| --- | --- |
| Kernel | One booted kernel (security on, no debug), never rebooted or reset |
| Iterations | 300 (baseline after 50) |
| Mix | Two ledgers (`l1` with alice and bob, `l2` with alice only), alternating two users: alice records an expense in `l1`, bob asks for the balances of `l2` |
| Assertions | bob is denied `l2` on every request (nothing of alice's request leaks); after the loop bob's balance in `l1` is exactly −150 (150 expenses of 2 split equally) |
| Memory | `memory_get_usage()` growth after the baseline below 4 MiB (the in-memory SQLite test database grows with the rows) |

It runs in `make test` and in CI.

## Static analysis

- PHPStan level max with the `nowo-tech/phpstan-frankenphp` classic, worker-strict and hardening rulesets
  (`make phpstan`, CI job "PHPStan").
- Igor (`composer igor`, `make igor`): 149 service files, 0 KO, 0 WARN. The `@igor-ignore` comments carry their reason:
  the grant / deny flags of the per-decision `SplitAccessCheckEvent`; the fields of `LedgerUnit`, created inside one
  write unit and never a service; the closures passed to `WriteRunnerInterface::write()`, which the runner calls at
  once and does not keep; the counter of the test-only `SequentialIdGenerator`.

## Host rules

- Your `SplitKitAccessCheckerInterface`, `SplitActorResolverInterface` and `SplitKitConfigProviderInterface`
  implementations must be stateless too (or reset per request); the contract test kit calls a checker twice in a row.
- If your application bypasses the services resetter, clearing your own entity managers between requests stays your
  job; SplitKit never touches them.
- Long erasures and purges belong on the console (`nowo:split-kit:member:erase`, `ledger:purge`), not in a worker
  request.
