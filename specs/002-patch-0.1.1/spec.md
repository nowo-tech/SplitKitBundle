# Feature Specification: after-commit savepoints and host adoption fixes (0.1.1)

**Feature Branch**: `fix/0.1.1`
**Created**: 2026-12-14
**Status**: Implemented for 0.1.1 (patch, no BC break, no schema change)
**Input**: Open items of the 0.1.0 audit (QSA-v2-1, QSA-v2-2), the same after-commit gap found in a sibling bundle
(work held across a host savepoint that is rolled back alone), and the findings of a host app adopting 0.1.0.
Baseline: [`../001-baseline/spec.md`](../001-baseline/spec.md).

## Summary

Inside a host transaction the bundle holds its events and audit until the host's outermost commit. 0.1.0 did not see
the host's savepoints, so a host that rolled back only its own nested part and committed the outer transaction got
events and audit for writes that were never stored, and committed work could vanish when the connection closed before
the drain. A host's test wrapper that keeps a driver transaction open made every MySQL write fail with error 1568.
Hosts also needed a single-settlement read, view flags for "a reason will be required", identifier-to-actor mapping on
the HTTP channel, host-shaped refs in the contract test kit, the right `sumMinor`, and recipe documentation.

## User scenarios

### US-01 — A rolled-back savepoint drops its after-commit work (Priority: P1)

- **Given** a host transaction, a nested level (DBAL nesting or a raw `SAVEPOINT` sent with `executeStatement()`), a
  bundle write inside it, **when** the host rolls back to that savepoint and commits the outer transaction, **then** no
  event and no audit record of that write is produced, and the balances are unchanged.
- **Given** work held before the savepoint, or inside a savepoint released earlier, **then** it still runs after the
  outer commit.
- Verified first by a PoC (`HostTransactionTest`) failing on 0.1.0 on SQLite, MySQL 8.4 and PostgreSQL 17.

### US-02 — Committed work survives a reconnect (Priority: P1)

- **Given** a host transaction that committed bundle work, **when** the connection is closed (or reconnects) before the
  next drain, **then** the work still runs at the next drain or boundary (QSA-v2-1).
- Work of a transaction still open when its connection closes is dropped with it.

### US-03 — Test wrappers with an open driver transaction (Priority: P1)

- **Given** a driver transaction DBAL does not count (dama/doctrine-test-bundle), **when** the bundle writes on MySQL /
  MariaDB with PDO, **then** no `SET TRANSACTION` is sent (`inTransaction()`) and the unit runs one level deeper with
  locking reads. On a driver that cannot report it, error 1568 refuses the write with a `LogicException` (never an
  implicit commit of the foreign transaction); any other failure of `SET TRANSACTION` is thrown.

### US-04 — Reads a form needs (Priority: P2)

- `SplitQueries::settlement(ref, id)` returns one `SettlementView` (`SPLIT_016` outside the ledger).
- `ExpenseView` exposes `ledgerRevision`, `hasLaterSettlement` (a still-recorded settlement after the expense) and
  `reasonRequired` (`hasLaterSettlement` and `audit.require_reason_after_settlement`); `SettlementView` exposes
  `ledgerRevision`. Additive, trailing constructor arguments with defaults.

### US-05 — Identifier to actor mapping on the HTTP channel (Priority: P2)

- **Given** an `actor_resolver` that implements `SplitUserActorResolverInterface`, **then** the guard, the voter and the
  default checker bind a security user to `actorFor($user)`; another actor than the user's is never bound; `system` is
  never a user's actor. Without the interface the identifier is the actor (0.1.0 behaviour).

### US-06 — Contract test kit with host-shaped refs (Priority: P2)

- `ledgerRef()` / `memberRef()` hooks (defaults unchanged); a baseline test (a member may view the ledger) fails when
  the checker refuses the refs, so the denials cannot pass vacuously.

### US-07 — `EXACT_SUM_MISMATCH` reports the sum (Priority: P3)

- `sumMinor` is the sum of all parts (saturated at `PHP_INT_MAX`), never the offending part.

### US-08 — Flex recipe documentation (Priority: P3)

- [`docs/RECIPE.md`](../../docs/RECIPE.md) documents the auto-generated recipe Flex runs until the recipe is published,
  the manual steps and the recipes-contrib submission (an owner step); `FlexRecipeTest` keeps the recipe valid.

## Requirements

- **FR-CONC-002**: The after-commit queue follows savepoints (`SAVEPOINT`, `RELEASE SAVEPOINT`, `ROLLBACK TO SAVEPOINT`
  through the driver middleware's `exec()`) and keeps committed work by the DBAL connection.
- **FR-CONC-003**: The write runner never changes the isolation level inside a driver transaction it did not open.
- **FR-QUERY-002**: Single settlement read and the view flags of US-04.
- **FR-ACCESS-002**: Optional user-to-actor mapping of US-05; the binding check stays strict.
- **FR-TEST-002**: Contract kit hooks and baseline of US-06.

## Out of scope

Everything else; QSA-4 (403/404 existence oracle on management operations) stays planned for 0.2.0.
