# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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
