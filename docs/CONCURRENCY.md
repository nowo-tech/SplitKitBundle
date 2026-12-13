# Concurrency (REQ-RUNTIME-003)

Money writes must stay correct when two people press "pay" at the same time, when a host calls the bundle inside its
own transaction, and when the database refuses a write because of a lock conflict.

## Table of contents

- [Write paths](#write-paths)
- [How a write unit runs](#how-a-write-unit-runs)
- [The ledger lock](#the-ledger-lock)
- [Locking reads and REPEATABLE READ](#locking-reads-and-repeatable-read)
- [Idempotency under concurrency](#idempotency-under-concurrency)
- [Conflict codes](#conflict-codes)
- [Rules applied](#rules-applied)
- [Host options](#host-options)
- [Tests and the Databases job](#tests-and-the-databases-job)
- [Residual risk](#residual-risk)

## Write paths

| Operation | Locks (in this order) | Re-checked inside the unit | Idempotency |
| --- | --- | --- | --- |
| `ensureLedger` | ledger row (insert-or-ignore on the unique ref) | currency of an existing ledger (after the unit) | natural (the ref) |
| `changeLedgerCurrency`, `lockLedger`, `unlockLedger` | ledger | access, facts exist | natural |
| `ensureMember`, `renameMember`, `leaveMember` | ledger, members | access, member count, balance | natural (the ref) |
| `createExpense` | ledger, members | access, status, members active, split | optional key |
| `correctExpense`, `voidExpense` | ledger, members, expense, current revision | access (settled or not), `expectedRevision`, status | optional key |
| `recordSettlement` | ledger, members | access, both parties, **pending amount** | **key required** |
| `voidSettlement` | ledger, members, settlement | access, window, status | optional key |
| `redactText` | ledger, fact | access | natural |
| `eraseMember`, `purgeLedger` | one unit per ledger / chunk | — | resumable runs |
| `verify --repair` | one unit per ledger | drift recomputed under the lock | natural |

## How a write unit runs

1. Outside the unit (no I/O but one read): resolve the context and actor, look the ledger up (visibility check), read
   the clock.
2. Inside one transaction (`WriteRunnerInterface`, transaction-doctrine `WriteUnit` around
   `DoctrineTransactionRunner::forConnection()` on `doctrine.connection`):
   1. **lock the ledger row** (`SELECT … FOR UPDATE`); a ledger being purged answers `SPLIT_001`;
   2. look up the idempotency record (a replay returns the stored result now);
   3. lock the ledger's member rows (`ORDER BY id`, always the same order);
   4. run the operation: **access check against the locked rows**, validation, split maths, fact rows, net deltas;
   5. check Σ net = 0 over the locked members (`SPLIT_013`), bump the ledger revision, write the idempotency record;
   6. commit.
3. After the commit: events, then the audit record. A replay or a no-op dispatches and audits nothing.

On a deadlock, lock-wait timeout or serialization failure the whole unit is replayed (up to
`transaction.max_replays`, full jitter); every attempt re-reads and re-locks everything, nothing is kept from an earlier
attempt.

## The ledger lock

Every write of a ledger starts by locking its row, so writes of one ledger are **serialised** while writes of other
ledgers run in parallel. Two settlements of the full pending amount at the same moment: the second waits for the
first to commit, then sees the new balances and gets `SPLIT_007` (P-05). Two corrections with the same
`expectedRevision`: the second sees the new revision and gets `SPLIT_005`.

On SQLite (no row locks) the unit first runs a no-op `UPDATE` of the ledger row, which takes the database write lock.

## Locking reads and REPEATABLE READ

MySQL / MariaDB default to REPEATABLE READ: a plain `SELECT` inside a transaction that already read sees the snapshot
of its first read, not later commits. A host that opened a transaction and read the balances before calling the
bundle would then compute the pending amount from stale data. Every read the bundle makes **inside** a unit that
decides something (ledger, members, expense, revision, existing facts, idempotency record) is a **locking read**
(`FOR UPDATE`), which always reads the latest committed row. `ConcurrencyTest::lockingReadsSeeCommittedWritesInsideAnOlderSnapshot`
proves it on every server.

## Idempotency under concurrency

The idempotency record is looked up after the ledger lock and written in the same transaction as the fact, so the same
key sent twice at once gives one fact: the second call waits on the ledger lock, then finds the record and returns the
original result (`replayed: true`). A request with the same key but different content gets `SPLIT_008`.

## Conflict codes

| Code | Meaning | Console exit | Safe to retry |
| --- | --- | --- | --- |
| `CONFLICT_001` | A lock conflict survived the replays; nothing was written | 5 | Yes, after `retryAfter` |
| `CONFLICT_002` | The same during a resumable run (`member:erase`, `ledger:purge`, `verify --repair`) after at least one unit committed | 6 | Run the command again: it resumes |

Both are transaction-contract's `ConcurrencyConflict` (`attempts`, `kind`, `retryAfter`, `committed`). Retry classes
(transaction-doctrine): MySQL 1213 / 1205, MariaDB 1020, PostgreSQL 40001 / 40P01 / 55P03. Unique violations and lost
connections are not conflicts: they propagate. In 0.1 there is no HTTP write path of the bundle; the 0.2 API answers
these codes with 409 (or 503), `Retry-After` and `X-Conflict-Code`.

## Rules applied

- The unit's registry (`ConnectionOnlyRegistry`) holds the connection and **no entity manager**: a replay rolls back
  the connection's leftover levels and never clears, resets or flushes an entity manager, the host's included.
- Inside a host transaction on the same connection the unit runs once, as a nested level (savepoint). A refused
  operation rolls back to its savepoint and rethrows the **original** exception; the host transaction stays usable at
  the same nesting level. If even that rollback fails, the connection is closed and the original exception rethrown.
- No HTTP, file or mail I/O inside a unit; events and audit come after the commit.
- Refs and keys are binary NO PAD on MySQL / MariaDB and compared with `===` in PHP (REQ-SEC-006).

## Host options

- **Same connection** (default): call the bundle inside your transaction when your own write and the ledger write
  must commit together (for example "plan finished" + `lockLedger`). Your rollback undoes the bundle's write.
- **Another connection**: the bundle commits on its own; make your side idempotent (the bundle's operations are).
- Messenger: do not wrap a handler that calls the bundle in `doctrine_transaction` middleware if you want replays:
  inside an outer transaction the unit runs once, nested, without replay.

## Tests and the Databases job

`tests/Integration/Database` runs on SQLite by default and on a server with `NOWO_TEST_DATABASE_URL`
(`make test-with-db`: MySQL 8.4, MySQL 9.7, MariaDB 11.4, PostgreSQL 17 from the `db` Compose profile).

- `ConcurrencyTest` (servers only, **two connections**): two full settlements at once ⇒ one recorded, the other
  waits, replays, gives up with `CONFLICT_001` while the first holds the lock, then gets `SPLIT_007`; a locking read
  inside an older REPEATABLE READ snapshot still refuses the second settlement; the same key twice ⇒ one row, the same
  answer; a correction race on the same revision ⇒ `SPLIT_005`; both connections stay usable.
- `HostTransactionTest`: the host's rollback undoes the unit; a refused operation leaves the host transaction usable.
- `DbalSplitOperationsTest` / `DbalQueriesAndMaintenanceTest`: every application test again on DBAL, including a
  write between the lookup and the lock that sees the purge, and partial erasure / purge runs.
- `SchemaTest`: attribute and XML mappings give the same schema; binary collations on MySQL / MariaDB.

The CI job **"Databases"** runs the suite on SQLite, MySQL 8.4, MySQL 9.7, MariaDB 11.4 and PostgreSQL 17
([GITHUB_CI.md](GITHUB_CI.md)).

## Residual risk

- DBAL 3 without `setNestTransactionsWithSavepoints(true)`: inside a host transaction a failure marks the whole host
  transaction rollback-only (DBAL's emulated nesting). DBAL 4 always uses savepoints.
- A busy ledger serialises its writers: each unit is short (a handful of indexed rows), but a ledger with thousands of
  members locks thousands of member rows per write; `limits.max_members_per_ledger` (500) bounds it.
- SQLite serialises every writer of the database file; use it for development and tests only.
