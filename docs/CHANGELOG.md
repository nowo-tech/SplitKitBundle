# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.2] - 2026-12-17

### Changed

- `PurgeSplitIdempotencyHandler` carries `#[AsMessageHandler]` (`handles: PurgeSplitIdempotency::class`, since the handler takes no argument; the explicit service tag stays, behaviour unchanged).

## [0.1.1] - 2026-12-14

Patch: savepoint-aware after-commit events, reconnect-safe drain, test-wrapper isolation fallback, actor mapping for non-id identifiers and host-adoption fixes. See [UPGRADING](https://github.com/nowo-tech/SplitKitBundle/blob/v0.1.1/docs/UPGRADING.md#to-011).

Patch for 0.1.1: the after-commit queue follows the host's savepoints and survives a reconnect, the write runner works
under test wrappers that keep a transaction open, plus host-adoption additions. No BC break, no schema change. See
[UPGRADING](UPGRADING.md#to-011).

### Fixed

- **Events and audit of writes the host rolled back to a savepoint.** Inside a host transaction, a rollback of only the
  host's own nested part (a DBAL nested level or a raw `ROLLBACK TO SAVEPOINT`) followed by the outer commit dispatched
  the events and audit of bundle writes that were never stored. `AfterCommitConnection` now reports `SAVEPOINT`,
  `RELEASE SAVEPOINT` and `ROLLBACK TO SAVEPOINT` to `AfterCommitQueue`, which drops the work held since the savepoint
  rolled back to and keeps work held before it or in a released savepoint (tests on SQLite, MySQL 8.4 / 9.7, MariaDB
  11.4, PostgreSQL 17). Double-quoted savepoint names keep their case; a name set again replaces the old savepoint.
- **Committed after-commit work lost on a reconnect (QSA-v2-1).** Committed work was keyed weakly by the native
  connection: a `Connection::close()` or a reconnect before the drain dropped it silently. It is now kept by the DBAL
  connection until the drain or the boundary.
- **MySQL error 1568 under a test wrapper.** The write runner sent `SET TRANSACTION ISOLATION LEVEL READ COMMITTED`
  whenever DBAL saw no transaction, so a wrapper that keeps a driver transaction open (dama/doctrine-test-bundle) failed
  with "Transaction characteristics can't be changed while a transaction is in progress". The runner now detects that
  transaction (PDO `inTransaction()`) and runs the unit one level deeper with locking reads, as inside a host
  transaction, instead of changing the isolation level. On a driver that cannot report it (mysqli), error 1568 refuses
  the write with a clear `LogicException` (DBAL's `START TRANSACTION` would commit the foreign transaction). Any other
  failure is still thrown. Under such a wrapper, listeners see events for writes the test later rolls back.
- **`EXACT_SUM_MISMATCH` parameters.** With a part above the total, `sumMinor` held that part instead of the sum of all
  parts. It is now always the sum (saturated at `PHP_INT_MAX`).

### Added

- `SplitQueries::settlement(ref, id)`: one settlement (`SPLIT_016` when it is not in the ledger).
- `ExpenseView::$ledgerRevision`, `$hasLaterSettlement` and `$reasonRequired` (a correction or a void will be
  `SPLIT_EXPENSE_CORRECT_SETTLED` and need a reason), `SettlementView::$ledgerRevision`; trailing constructor arguments
  with defaults.
- `SplitUserActorResolverInterface` (`actorFor(object $user)`): a host whose security identifiers are not its actor refs
  (e-mail sign-in) binds users to actors through its `actor_resolver`; the guard (`SplitKitGuard::actorFor()`), the
  voter and the default checker use it. `SecurityActorResolver` implements it with the identifier (unchanged default).
  The binding stays strict: a user acts only as its own mapped actor, never as `system`.
- Contract test kit: `ledgerRef()` / `memberRef()` hooks for host-shaped refs (UUIDs) and a baseline check (a member may
  view the ledger) that fails when a checker refuses the kit's refs instead of passing every denial vacuously.
- `docs/RECIPE.md` (recipe status, manual steps until it is on `symfony/recipes-contrib`, submission) and
  `FlexRecipeTest`.

### Changed

- `LedgerStoreInterface` (internal port) gains `findSettlement()` and `latestRecordedSettlementRevision()`.
- The default checker and the guard deny a security user whose identifier is the reserved `system` (it was already no
  actor for the resolver and the voter).

### Documentation

- CONCURRENCY: savepoints, close / reconnect, test wrappers; listeners take the actor from the event, never from the
  current token (QSA-v2-2). SECURITY: user binding on the HTTP channel. USAGE: actor mapping, single settlement, view
  flags, contract kit hooks.

## [0.1.0] - 2026-12-14

First release: group expense ledger with integer minor units, equal/exact/basis-point/share splits, minimum suggested transfers, capped idempotent settlements under a ledger lock, deny-by-default access port, GDPR erasure/export and console. See [UPGRADING](https://github.com/nowo-tech/SplitKitBundle/blob/v0.1.0/docs/UPGRADING.md#to-010).

First release (0.1.0): core, storage, access port, console and demo ([CONTRACT.md](CONTRACT.md) slice A).

### Added

- Group expense ledgers over opaque host refs (`LedgerRef`, `MemberRef`, `ActorRef`), one currency and exponent per
  ledger, integer minor units only (`MinorAmountParser`, `MinorAmountFormatter`).
- `Splitter`: equal, exact, percentage (basis points) and shares, largest-remainder rounding, ties by member ref byte
  order (Q-SPL-5, Q-SPL-9); Σ parts = total always.
- Materialised balances (`net_minor`) with the Σ = 0 invariant checked before every commit; `BalanceSheet`.
- `TransferPlanner`: exact minimum transfers (`sk-min-1`) up to `transfers.exact_max_members` non-zero balances
  (default 12, max 16), deterministic greedy (`sk-greedy-1`) above, with a `minimal` flag (Q-SPL-2); 48 published golden
  vectors.
- `SplitOperations`: ensure / lock / unlock ledgers, change the currency of an empty ledger, ensure / rename / leave
  members, create / correct (revisions, optimistic `expectedRevision`) / void expenses, record (capped at the pending
  amount of the pair, Q-SPL-3) / void settlements, redact free text, erase members (pseudonyms, Q-SPL-10), purge ledgers.
- `SplitQueries`: ledger, balances with suggested transfers, keyset pages of expenses and settlements, expense
  history, member data export (GDPR Art. 15 / 20). `LedgerMaintenance`: verify / repair balances, purge idempotency
  records.
- Write units (transaction-doctrine): ledger row lock (`SELECT … FOR UPDATE`), locking reads correct under REPEATABLE
  READ, replay on deadlock / lock wait / serialization failure, `ConcurrencyConflict` after the last attempt, savepoint
  inside a host transaction. On MySQL / MariaDB a unit that opens its own transaction runs it at READ COMMITTED and
  reads after the ledger lock without row locks (locking reads only when nested in a host transaction), so writers of
  different ledgers never wait for each other.
- "A settlement recorded after the expense" (Q-SPL-4) compares ledger revisions stored on the expense and the
  settlement (`ledger_revision` columns), never the clock; the clock is read after the ledger lock.
- Idempotency keys per (ledger, actor, operation, key) with a request hash; required for settlements by default; kept
  for the ledger's life unless `idempotency.ttl` (Q-SPL-7).
- Access: `SPLIT_*` voter, deny-by-default `ConfigurableSplitKitAccessChecker` (settlements by a party only, Q-SPL-6;
  settled corrections by managers with a reason, Q-SPL-4), `nowo_split_kit.access_check` event, access re-checked
  inside the write unit; `SplitKitAccessCheckerContractTestCase` for host checkers.
- Events after commit (ids only; inside a host transaction after its outermost commit, once no transaction is open
  on the connection, and dropped on its rollback, through the `AfterCommitMiddleware` DBAL middleware and
  `AfterCommitQueue`), audit sink with an AuditKit bridge (log channel `split_kit` otherwise), CurrencyKit
  exponent bridge, Scheduler bridge for the idempotency purge.
- `LedgerMaintenance::verify()` logs a failing audit sink after a repair instead of reporting the repair as failed.
- Console: `nowo:split-kit:ledger:show`, `verify`, `member:erase`, `ledger:purge`, `idempotency:purge`.
- Seven bundle-owned tables written through DBAL, read-only Doctrine mapping (attribute or XML, Q-SPL-8), table prefix,
  binary NO PAD collations for refs on MySQL / MariaDB.
- Runtime settings provider (`SplitKitConfigProviderInterface`, REQ-RUNTIME-004).
- Translations in 10 locales (en, es, ca, eu, gl, fr, pt, it, de, nl), domain `NowoSplitKitBundle`.
- Demo `demo/symfony8` (Symfony 8.2, FrankenPHP worker, MySQL 8.4, UiKit + FormKit) with Playwright e2e and WebP
  screenshots.
- CI on PHP 8.2–8.5 × Symfony 7.4 / 8.1 / 8.2, database suite on SQLite, MySQL 8.4, MySQL 9.7, MariaDB 11.4 and
  PostgreSQL 17, 100 % coverage, PHPStan max, Rector, PHP-CS-Fixer, Deptrac, Igor.
