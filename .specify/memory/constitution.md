# SplitKitBundle Constitution

## Core Principles

### I. Documented integrator contract
Product behaviour lives in `docs/CONTRACT.md` (contract v1.0: owner answers Q-SPL-1 … 12 of 2026-12-13, plus the
0.1.0 deviations), `specs/001-baseline/spec.md`, `docs/SPEC-DRIVEN-DEVELOPMENT.md` and the integrator docs
(`USAGE.md`, `CONFIGURATION.md`, `ALGORITHMS.md`, `CONCURRENCY.md`). The code is the reference for
0.1.0; demos are illustrative unless promoted in the spec.

### II. Spec-first, test-proven
PHPUnit, PHPStan (level max, FrankenPHP rulesets) and Deptrac are the mechanical proof. Behavioural changes require
tests; the coverage of `src/` (including `src/Testing`) stays at 100 %.

### III. 100% code inventory traceability
Every production file under `src/` appears in `specs/001-baseline/code-inventory.md` with a semantic requirement id.
New, moved or removed files update the inventory in the same pull request.

### IV. Cursor + Spec Kit
GitHub Spec Kit is initialized with **Cursor Agent** (`cursor-agent`, scripts `sh`). Skills live in
`.cursor/skills/speckit-*`.

### V. Symfony compatibility
Follow the PHP (`>=8.2 <8.7`) and Symfony (`^7.4 || ^8.0`) ranges of `composer.json` and the README badges.

### VI. Standard by default, DDD opt-in
Works out of the box in a standard Symfony project (attribute mapping, default checker with manager roles, the
security user as actor); usable from a strict DDD / hexagonal host (own checker and actor resolver, XML mapping,
separate connection or entity manager, events mapped to its outbox). Public contracts are interfaces and value objects without Symfony, Doctrine or
HTTP types; layers are checked by Deptrac. Both host kinds are tested.

### VII. Exact money, fail closed
Amounts are integer minor units; splits are deterministic (largest remainder, ties by ref byte order) and always add
up; Σ net = 0 per ledger is checked before every commit. Every write locks the ledger row, uses locking reads and
re-checks access inside the unit; settlements are capped at the pending amount and keyed for idempotency. The bundle
never persists, flushes, clears or resets an entity manager (DBAL only). Refs compare byte for byte; access is denied
by default (managers: nobody); messages and logs never carry labels or notes.

### VIII. Worker-safe
FrankenPHP worker mode with the kernel kept alive and not reset: no request, user or ledger state in services and no
memo; a 300-request worker test proves flat memory and no leak between two actors.

## Governance
Amendments update this file, the baseline spec when principles affect behavior, and `docs/CHANGELOG.md` when
consumer-visible.

**Version**: 1.0.0 | **Ratified**: 2026-12-13 | **Last Amended**: 2026-12-13
