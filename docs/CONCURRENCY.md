# Concurrency (REQ-RUNTIME-003)

Money writes must stay correct when two people press "pay" at the same time, when a host calls the bundle inside its
own transaction, and when the database refuses a write because of a lock conflict.

## Table of contents

- [Write paths](#write-paths)
- [How a write unit runs](#how-a-write-unit-runs)
- [The ledger lock](#the-ledger-lock)
- [Reads after the lock and REPEATABLE READ](#reads-after-the-lock-and-repeatable-read)
- [Idempotency under concurrency](#idempotency-under-concurrency)
- [MySQL binary log format](#mysql-binary-log-format)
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

1. Outside the unit (no I/O but one read): resolve the context and actor, look the ledger up (visibility check).
2. Inside one transaction (`WriteRunnerInterface`, transaction-doctrine `WriteUnit` around
   `DoctrineTransactionRunner::forConnection()` on `doctrine.connection`):
   0. on MySQL / MariaDB, when the unit opens its own transaction: `SET TRANSACTION ISOLATION LEVEL READ COMMITTED`
      (see below). When a PDO transaction DBAL does not count is already open (`inTransaction()`: a test wrapper such
      as dama/doctrine-test-bundle), the isolation level cannot change: the unit runs one level deeper instead, with
      locking reads, exactly as inside a host transaction. On a driver that cannot report it (mysqli), MySQL answers
      error 1568 and the write is refused with a `LogicException`: DBAL's `START TRANSACTION` would otherwise commit the
      foreign transaction implicitly;
   1. **lock the ledger row** (`SELECT … FOR UPDATE`); a ledger being purged answers `SPLIT_001`; read the clock
      (after the lock, so the facts of one ledger get timestamps in commit order);
   2. look up the idempotency record (a replay returns the stored result now);
   3. lock the ledger's member rows (`ORDER BY id`, always the same order);
   4. run the operation: **access check against the locked rows**, validation, split maths, fact rows, net deltas;
   5. check Σ net = 0 over the locked members (`SPLIT_013`), bump the ledger revision, write the idempotency record;
   6. commit.
3. After the commit: events, then the audit record. When the unit joined a **host transaction**, they wait for the
   host's outermost commit and are dropped if the host rolls back, or rolls back to a savepoint set before the unit
   (REQ-ARCH-001 rule 7; a DBAL middleware on the bundle's connection reports the commit, the rollback and the
   savepoints, see [Host options](#host-options)). They never run inside the commit
   itself, only once the connection is back at nesting level 0 with no transaction open, so a listener or an audit
   sink may write on the same connection in its own transaction. A replay or a no-op dispatches and audits nothing.

On a deadlock, lock-wait timeout or serialization failure the whole unit is replayed (up to
`transaction.max_replays`, full jitter); every attempt re-reads and re-locks everything, nothing is kept from an earlier
attempt.

## The ledger lock

Every write of a ledger starts by locking its row, so writes of one ledger are **serialised** while writes of other
ledgers run in parallel. Two settlements of the full pending amount at the same moment: the second waits for the
first to commit, then sees the new balances and gets `SPLIT_007` (P-05). Two corrections with the same
`expectedRevision`: the second sees the new revision and gets `SPLIT_005`.

On SQLite (no row locks) the unit first runs a no-op `UPDATE` of the ledger row, which takes the database write lock.

## Reads after the lock and REPEATABLE READ

Every read that decides something inside a unit (members, expense, revision, existing facts, later settlements,
idempotency record) runs **after** the ledger lock and reads rows that are only written under that same lock.

- **Own transaction** (the usual case): on MySQL / MariaDB the unit's transaction runs at **READ COMMITTED**
  (`SET TRANSACTION`, which applies to the next transaction only and leaves the session's level alone), and these are
  **plain reads**: they see the latest committed rows, which nobody else can change while the ledger is locked, and
  they lock nothing. A locking read would lock every row its index scan touches (InnoDB does this even at READ
  COMMITTED) and, under REPEATABLE READ, the gap where a missing row would be (a new idempotency key, a ledger without
  facts), so a writer of **another ledger** would wait for this unit. `ConcurrencyTest::writersOfAnotherLedgerDoNotWait`
  holds a unit open on one ledger while a second connection records a settlement with the same key and adds a member
  on another ledger: neither waits. PostgreSQL has no gap locks; SQLite serialises every writer anyway.
- **Nested in a host transaction**: MySQL / MariaDB default to REPEATABLE READ, where a plain `SELECT` inside a
  transaction that already read sees the snapshot of its first read, not later commits. A host that opened a
  transaction and read the balances before calling the bundle would let a plain read compute the pending amount from
  stale data, so nested units use **locking reads** (`FOR UPDATE`), which always read the latest committed row.
  `ConcurrencyTest::lockingReadsSeeCommittedWritesInsideAnOlderSnapshot` proves it on every server. The unit keeps the
  host's isolation level; under REPEATABLE READ its locking reads can make writers of other ledgers wait until the
  host commits: still correct, only slower. Hosts that call the bundle inside long transactions should run them at
  READ COMMITTED.

## Idempotency under concurrency

The idempotency record is looked up after the ledger lock and written in the same transaction as the fact, so the same
key sent twice at once gives one fact: the second call waits on the ledger lock, then finds the record and returns the
original result (`replayed: true`). A request with the same key but different content gets `SPLIT_008`.

## MySQL binary log format

On MySQL / MariaDB the bundle's own transactions run at READ COMMITTED. With binary logging enabled, the server needs
`binlog_format` **ROW** (the default since MySQL 5.7.7 and in MariaDB 10.2.4+) or **MIXED**: under `STATEMENT`,
writes at READ COMMITTED fail with error 1665 ("Cannot execute statement: impossible to write to binary log since
BINLOG_FORMAT = STATEMENT and at least one table uses a storage engine limited to row-based logging…").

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
  must commit together (for example "plan finished" + `lockLedger`). Your rollback undoes the bundle's write, and the
  bundle's events and audit wait for your outermost commit (dropped on rollback). The middleware
  (`AfterCommitMiddleware`, tag `doctrine.middleware` on `doctrine.connection`, registered automatically with
  DoctrineBundle) only marks them committed during the driver COMMIT, when DBAL still reports an open level; they run
  after it, once no transaction is open: at the bundle's next write on that connection, or at the end of the main
  request (`kernel.finish_request`, before the response is sent), console command or Messenger message, whichever
  comes first. Call `AfterCommitQueue::drain()` (service `Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue`)
  right after your commit if you need them sooner. On a connection built without the middleware, events and audit
  run right after the unit. Work that cannot run at the end of the request, command or message (a transaction that
  never committed, or one still open) is dropped with a warning.
- **Your savepoints**: the middleware follows `SAVEPOINT`, `RELEASE SAVEPOINT` and `ROLLBACK TO SAVEPOINT` on the
  connection (DBAL's nested levels and raw statements sent with `executeStatement()`). A rollback to a savepoint drops
  the events and audit of every unit that ran since that savepoint was set; work held before it, and work of a
  savepoint released earlier, is kept. Savepoint statements sent through `executeQuery()` or a prepared statement with
  parameters are not seen; use `executeStatement()` or DBAL's nesting. Unquoted (and MySQL back-ticked) names are
  compared case-insensitively, double-quoted ones as written (PostgreSQL); on SQLite and MySQL, where quoted names are
  case-insensitive too, never use two names that differ only in case. Setting a name again replaces the tracked
  savepoint (MySQL deletes the old one; on PostgreSQL the shadowed older one is no longer tracked after the new one is
  released): do not reuse a savepoint name you may roll back to later.
- **Close or reconnect**: committed work is kept by the DBAL connection, not by its native handle, so a
  `Connection::close()` (or DBAL's reconnect) before the drain does not lose it. Work of a transaction still open when
  the connection closes is dropped with it (the server rolled the transaction back).
- **Listeners and the actor**: held work runs later, possibly while another call is running (a console command that
  writes for several actors runs the earlier unit's events inside the next unit's call, at its drain). Take the actor
  from the event (`SplitLedgerEvent::$actor`, `$channel`) or the audit record, never from the current security token or
  a "current actor" service.
- **Test wrappers** that keep a PDO transaction open (dama/doctrine-test-bundle): supported, see step 0 of
  [How a write unit runs](#how-a-write-unit-runs). Events and audit run right after each unit (DBAL is back at level 0),
  so **listeners see events for writes the test later rolls back** with the wrapper's transaction: a listener that
  writes elsewhere (a file, a queue, another connection) keeps those effects. A transaction opened behind DBAL's back
  without such a wrapper is not supported: with PDO, DBAL's own begin fails ("There is already an active
  transaction"); with mysqli the write is refused with a `LogicException` (error 1568).
- **Another connection**: the bundle commits on its own; make your side idempotent (the bundle's operations are).
- Messenger: do not wrap a handler that calls the bundle in `doctrine_transaction` middleware if you want replays:
  inside an outer transaction the unit runs once, nested, without replay.

## Tests and the Databases job

`tests/Integration/Database` runs on SQLite by default and on a server with `NOWO_TEST_DATABASE_URL`
(`make test-with-db`: MySQL 8.4, MySQL 9.7, MariaDB 11.4, PostgreSQL 17 from the `db` Compose profile).

- `ConcurrencyTest` (servers only, **two connections**): two full settlements at once ⇒ one recorded, the other
  waits, replays, gives up with `CONFLICT_001` while the first holds the lock, then gets `SPLIT_007`; a locking read
  in a nested unit inside an older REPEATABLE READ snapshot still refuses the second settlement; the same key twice ⇒ one row, the same
  answer; a correction race on the same revision ⇒ `SPLIT_005`; both connections stay usable.
- `ConcurrencyTest::writersOfAnotherLedgerDoNotWait`: no gap lock of an open unit makes a writer of another ledger
  wait.
- `HostTransactionTest`: the host's rollback undoes the unit and drops its events and audit; they follow the outermost
  commit (not an inner one); a rollback of the host's own nested level (DBAL or raw savepoint) drops only the work
  held since it, a released savepoint keeps its work; committed work survives a close before the drain; held work is
  dropped at the boundary; a refused operation leaves the host transaction usable.
- `TestWrapperTransactionTest`: a PDO transaction DBAL does not count (like dama/doctrine-test-bundle): no
  `SET TRANSACTION` (MySQL error 1568), the units run nested and the balances stay exact.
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
