# Feature Specification: SplitKitBundle baseline

**Feature Branch**: `001-baseline`
**Created**: 2026-12-13
**Status**: Baseline of release 0.1.0 (domain, application, storage, access port, console, demo)
**Input**: Design contract [`docs/CONTRACT.md`](../../docs/CONTRACT.md) v1.0 (answers and 0.1.0 deviations in §24) and
the 0.1.0 source tree.

Related: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md),
[`docs/CONFIGURATION.md`](../../docs/CONFIGURATION.md), [`docs/USAGE.md`](../../docs/USAGE.md),
[`docs/ALGORITHMS.md`](../../docs/ALGORITHMS.md), [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md),
[`docs/SECURITY.md`](../../docs/SECURITY.md), [`docs/PRIVACY.md`](../../docs/PRIVACY.md),
[`code-inventory.md`](code-inventory.md).

## Summary

SplitKitBundle is a group expense ledger for Symfony. A host keeps one **ledger** per group (opaque `LedgerRef`) with
**members** (opaque `MemberRef`), records **expenses** split in four modes and **settlements** between members, and
reads **balances** with the minimum **suggested transfers**. Amounts are integer minor units. Writes run in DBAL write
units that lock the ledger row; settlements are capped at the pending amount of the pair and idempotent. The
configuration root is `nowo_split_kit` (strict). Main surfaces: `SplitOperations`, `SplitQueries`,
`LedgerMaintenance`, the `SPLIT_*` voter, the `nowo_split_kit.access_check` event, the console commands
`nowo:split-kit:{ledger:show,verify,member:erase,ledger:purge,idempotency:purge}`, seven bundle tables
(`<prefix>split_*`, DBAL writes, read-only mapping) and the access checker contract test kit in `src/Testing`.

## User scenarios

### US-01 — Split an expense exactly (Priority: P1)

- **Given** a ledger in EUR (2 decimals) with members a, b, c, **when** a pays 100,01 EUR split equally, **then** the
  shares are 3334, 3334, 3333 and the nets +6667, −3334, −3333 (P-04).
- **Given** a percentage split, **when** the basis points do not add up to 10 000, **then** `SPLIT_003`
  (`percent_sum_not_10000`) and nothing is written.
- **Given** any split, **when** the participants are given in another order, **then** the parts are identical.

### US-02 — Balances and suggested transfers (Priority: P1)

- **Given** up to `exact_max_members` non-zero balances, **when** the balances are read, **then** the transfers are
  the minimum number (`sk-min-1`, `minimal: true`), sorted by (from, to).
- **Given** more members, **then** a deterministic greedy plan (`sk-greedy-1`, `minimal: false`) settles everybody in
  at most k − 1 transfers.

### US-03 — Record a payment once, never too much (Priority: P1)

- **Given** bob owes alice 33,34, **when** bob records 33,35, **then** `SPLIT_007` with `pendingMinor` 3334.
- **Given** two "pay all" requests at the same moment on two connections, **then** one settlement is recorded and
  the other gets `SPLIT_007` (P-05).
- **Given** a retried request with the same key, **then** the original result is returned (`replayed`), one row.
- **Given** carol (not a party), **when** she records "bob paid alice", **then** access denied.

### US-04 — Corrections and voids (Priority: P1)

- **Given** an expense at revision 1, **when** its creator corrects it with `expectedRevision` 1, **then** revision 2
  replaces it in the balances and revision 1 stays in the history; a second correction with 1 gets `SPLIT_005`.
- **Given** a settlement recorded after the expense, **when** the creator corrects it, **then** access denied; a
  manager with a reason may. "After" compares ledger revisions, never the clock: an expense written after a
  settlement in the same second is not settled.

### US-05 — Access (Priority: P1)

- **Given** a non-member, **when** it reads a ledger, **then** `ACCESS_001` (worded like a missing ledger).
- **Given** a listener on `nowo_split_kit.access_check` that denies, **then** the action is denied even for a manager.
- **Given** a custom checker, **when** the contract test kit runs, **then** it proves the default rules a host must
  keep.

### US-06 — Worker mode and contention (Priority: P2)

- **Given** one kernel kept alive, **when** 300 requests alternate two users and two ledgers, **then** nothing leaks
  and memory stays flat.
- **Given** a lock held by another connection, **then** the unit replays and gives up with `CONFLICT_001`, nothing
  written, connection usable.

### US-07 — GDPR (Priority: P2)

- **Given** a member erased, **then** its ref becomes `erased:<uuid>`, its label is removed, its actor refs are
  pseudonymised, its idempotency rows deleted, and every balance stays the same.
- **Given** a DSAR, **then** `exportMemberData()` returns every ledger, revision and settlement of the member.

## Functional requirements

### Bundle and DI

- **FR-BUNDLE-001**: `NowoSplitKitBundle` (alias `nowo_split_kit`) with a strict configuration tree; `ui.enabled` and
  `api.enabled` must stay false in 0.1.
- **FR-BUNDLE-002**: Settings served per operation by `SplitKitConfigProviderInterface` and clamped by
  `SplitKitSettings` (REQ-RUNTIME-004).
- **FR-BUNDLE-003**: Optional bridges (AuditKit, CurrencyKit, Scheduler) compiled in only when their services exist.

### Identifiers and money

- **FR-ID-001**: Refs and keys compare exactly; invalid text (control / format characters, edge whitespace, invalid
  UTF-8, too long) is refused with `SPLIT_014`.
- **FR-MONEY-001**: Amounts are `int` minor units within `max_amount_minor` (hard ceiling 999 999 999 999); the parser
  never rounds; the formatter prints the ledger's exponent.

### Split, balances, transfers

- **FR-SPLIT-001**: Equal, exact, percentage (basis points) and shares, largest remainder, ties by ref byte order;
  Σ parts = total.
- **FR-BAL-001**: Materialised nets updated by deltas; Σ net = 0 checked before every commit (`SPLIT_013`).
- **FR-TRANSFER-001**: `sk-min-1` up to `exact_max_members` (≤ 16), `sk-greedy-1` above; published golden vectors.

### Operations

- **FR-LEDGER-001**: Ensure (idempotent), lock, unlock, change currency while empty (`SPLIT_010`).
- **FR-MEMBER-001**: Ensure, rename, leave (zero balance by default, `SPLIT_011`), `max_members_per_ledger`
  (`SPLIT_015`).
- **FR-EXPENSE-001**: Create, correct as a revision with `expectedRevision` (`SPLIT_005`), void (`SPLIT_006`).
- **FR-EXPENSE-002**: After a later settlement, corrections and voids need `SPLIT_EXPENSE_CORRECT_SETTLED` and a reason.
- **FR-SETTLE-001**: Record capped at the pending amount of the pair (`SPLIT_007`), parties only, distinct parties
  (`SPLIT_012`); void by the recorder within the window or a manager.
- **FR-QUERY-001**: Ledger, balances with transfers, keyset pages of expenses and settlements, expense history.

### Concurrency and idempotency

- **FR-CONC-001**: One write unit per operation: ledger row lock, fresh reads after it (plain at READ COMMITTED in an
  own transaction, locking when nested; writers of other ledgers never wait), access re-checked inside, replay on
  lock conflicts, `ConcurrencyConflict` after the last attempt, savepoint inside a host transaction.
- **FR-IDEM-001**: Idempotency records per (ledger, actor, operation, key) with a request hash, written in the same
  transaction; replay returns the original result; reuse with another request is `SPLIT_008`; required for
  settlements by default (`SPLIT_017`); kept for the ledger's life or `ttl`.

### Storage

- **FR-STORAGE-001**: Seven bundle tables written by DBAL; read-only mapping (attribute or XML) with the prefix and
  binary collations; both mappings give the same schema.
- **FR-STORAGE-002**: Verify / repair balances; purge idempotency records older than the TTL.

### Access

- **FR-ACCESS-001**: Deny-by-default checker (members view and add; creator or payer corrects; parties settle;
  managers by role), guard with channels (http, host, console), access-check event, `SPLIT_*` voter.
- **FR-ACCESS-002**: Contract test kit for host checkers.

### Privacy

- **FR-GDPR-001**: Erasure by pseudonym in every ledger (resumable), export of a member's data, ledger purge (chunked,
  resumable), text redaction.

### Audit and events

- **FR-AUDIT-001**: Events after commit with ids only (after the host's outermost commit, once no transaction is open,
  when a unit joined a host transaction; dropped on its rollback); audit records through AuditKit or the log; an audit failure
  never undoes a write.

### Console

- **FR-CONSOLE-001**: `ledger:show`, `verify`, `member:erase`, `ledger:purge`, `idempotency:purge` with documented exit
  codes (0, 1, 2, 5, 6, 8).

### Translations

- **FR-I18N-001**: Error messages in 10 locales, domain `NowoSplitKitBundle`.

## Key entities

| Entity | Meaning |
| --- | --- |
| Ledger | A group's account book: ref, currency, exponent, status, revision |
| Member | A participant: ref, label, status, net |
| Expense / ExpenseRevision / ShareLine | A payment for the group and its revisions with shares |
| Settlement | A payment between two members |
| IdempotencyRecord | The stored result of a keyed write |

## Success criteria

- **SC-001**: 100 % line coverage of `src/`; PHPStan max, Deptrac, Rector, PHP-CS-Fixer and Igor clean.
- **SC-002**: The database suite passes on SQLite, MySQL 8.4, MySQL 9.7, MariaDB 11.4 and PostgreSQL 17, including the
  two-connection race tests.
- **SC-003**: The worker test (300 requests, one kernel) passes with flat memory.
- **SC-004**: The demo's Playwright e2e passes (split, settlement cap, idempotent replay, non-member denied, phone
  width).

## Non-goals

Payments or money movement; multi-currency ledgers; receipts and categories; UiKit pages and a JSON API in 0.1
(0.2.0); host-owned entities extending bundle classes.

## Assumptions

- The host owns identities and membership; it passes refs and keeps the member list in sync.
- One currency per ledger in 0.x.

## Validation commands

```bash
make test-coverage-100
make test-with-db
make phpstan igor
composer deptrac
make release-check
```
