# Split kit bundle (SplitKitBundle). Contract v1.0

Status 2026-12-13: **v1.0, every question answered (section 24).** The owner approved the bundle and accepted every
recommended answer of `QUESTIONS.md`. Repository `nowo-tech/SplitKitBundle` (public,
MIT); 0.1.0 is built on `feat/0.1.0`; the owner registers `nowo-tech/split-kit-bundle` on Packagist before the first
tag. The 0.1.0 deviations from this text are listed in section 24.

## Table of contents

- [Summary (10 lines)](#summary-10-lines)
- [Sources read for this contract](#sources-read-for-this-contract)
- [0. Findings that shaped the contract](#0-findings-that-shaped-the-contract)
- [1. Purpose and non-goals](#1-purpose-and-non-goals)
- [2. Package](#2-package)
- [3. Shape](#3-shape)
- [4. Layout and architecture rules (REQ-ARCH-001 / 002)](#4-layout-and-architecture-rules-req-arch-001--002)
- [5. Domain model (all `final readonly`, validated in the constructor)](#5-domain-model-all-final-readonly-validated-in-the-constructor)
  - [5.1 Identifiers (REQ-SEC-006: exact, no trimming, no folding)](#51-identifiers-req-sec-006-exact-no-trimming-no-folding)
  - [5.2 Aggregates and facts](#52-aggregates-and-facts)
  - [5.3 Input and output DTOs (Application)](#53-input-and-output-dtos-application)
  - [5.4 Enums](#54-enums)
  - [5.5 Exceptions (`Domain\Exception`, base `SplitKitException`) and codes](#55-exceptions-domainexception-base-splitkitexception-and-codes)
- [6. Money and rounding rules](#6-money-and-rounding-rules)
- [7. Split algorithm (`Domain\Splitter`, pure, deterministic)](#7-split-algorithm-domainsplitter-pure-deterministic)
  - [7.1 Equal](#71-equal)
  - [7.2 Exact](#72-exact)
  - [7.3 Percentage (basis points, Q-SPL-9)](#73-percentage-basis-points-q-spl-9)
  - [7.4 Shares](#74-shares)
  - [7.5 Largest-remainder rule (percentage and shares)](#75-largest-remainder-rule-percentage-and-shares)
  - [7.6 Overflow bounds](#76-overflow-bounds)
  - [7.7 Worked examples](#77-worked-examples)
- [8. Balances and suggested transfers](#8-balances-and-suggested-transfers)
  - [8.1 Balance](#81-balance)
  - [8.2 Suggested transfers (`Domain\TransferPlanner`, pure)](#82-suggested-transfers-domaintransferplanner-pure)
  - [8.3 Pending amount of a pair (Q-SPL-3)](#83-pending-amount-of-a-pair-q-spl-3)
- [9. Write semantics, locking and idempotency (REQ-RUNTIME-003)](#9-write-semantics-locking-and-idempotency-req-runtime-003)
  - [9.1 Write units](#91-write-units)
  - [9.2 Ledger lock](#92-ledger-lock)
  - [9.3 Idempotency (Q-06, P-05)](#93-idempotency-q-06-p-05)
  - [9.4 Write-path table (docs/CONCURRENCY.md)](#94-write-path-table-docsconcurrencymd)
- [10. Storage](#10-storage)
- [11. Access (house pattern, REQ-UI-002 shape) and SPI](#11-access-house-pattern-req-ui-002-shape-and-spi)
  - [11.1 Actions and voter attributes](#111-actions-and-voter-attributes)
  - [11.2 Ports](#112-ports)
  - [11.3 Default policy (`ConfigurableSplitKitAccessChecker`), deny by default](#113-default-policy-configurablesplitkitaccesschecker-deny-by-default)
- [12. Events, audit, console](#12-events-audit-console)
  - [12.1 Events (`Domain\Event`, dispatched after commit, VOs and ids only)](#121-events-domainevent-dispatched-after-commit-vos-and-ids-only)
  - [12.2 Expense history](#122-expense-history)
  - [12.3 Audit](#123-audit)
  - [12.4 Console (`nowo:split-kit:*`)](#124-console-nowosplit-kit)
- [13. Privacy (GDPR, Q-SPL-10)](#13-privacy-gdpr-q-spl-10)
- [14. Optional UI (0.2.0; UiKit + FormKit, REQ-UI-001 / 003, REQ-DEMO-014 / 015)](#14-optional-ui-020-uikit--formkit-req-ui-001--003-req-demo-014--015)
- [15. Optional JSON API (0.2.0; public API path rule)](#15-optional-json-api-020-public-api-path-rule)
- [16. Configuration tree](#16-configuration-tree)
- [17. Worker mode (FrankenPHP, kernel reset false; REQ-RUNTIME-002)](#17-worker-mode-frankenphp-kernel-reset-false-req-runtime-002)
- [18. Standard vs DDD host (REQ-ARCH-001)](#18-standard-vs-ddd-host-req-arch-001)
- [19. Integration sketches (informative)](#19-integration-sketches-informative)
- [20. Phases](#20-phases)
- [21. Test strategy (PHPUnit, 100 % PHP coverage, PHPStan max, real databases)](#21-test-strategy-phpunit-100--php-coverage-phpstan-max-real-databases)
- [22. Docs set](#22-docs-set)
- [23. REQ mapping](#23-req-mapping)
- [24. Answers](#24-answers)
  - [0.1.0 deviations from this contract](#010-deviations-from-this-contract)

## Summary (10 lines)

1. A **group expense ledger** for any Symfony host: ledgers and members are referenced by **opaque host ids**
   (string / UUID); the bundle never owns users, groups or plans. One ledger = one currency (ISO code + minor units)
   in 0.x; every amount is an **integer in minor units** ("cents"); no float anywhere.
2. An expense has one payer (who may not participate), a total and participants split **equal / exact / percentage
   (basis points) / shares**; parts always add up to the total; leftover units go by **largest remainder, ties by
   member id byte order** (equal split: first members in id order, P-04: 10001 / 3 = 3334, 3334, 3333).
3. **Balance** of a member = advanced − own shares + settlements sent − settlements received; the sum over a ledger is
   always 0 (checked on every write). Balances are **materialised per member** and updated in the same transaction
   as the fact that changes them; `verify` recomputes them from the facts.
4. **Suggested transfers** are deterministic: exact minimum number of transfers for up to 12 non-zero members
   (zero-sum partition DP), deterministic greedy above that; ties by member id byte order (Q-SPL-2).
5. **Settlements** record a payment made outside the app as a separate fact; partial settlement allowed up to the
   **pending amount** of the pair (Q-SPL-3); idempotent by **ledger + actor + operation + idempotency key** (same
   key, same request ⇒ the original answer; same key, other request ⇒ 422).
6. **Corrections and voids** of expenses (and voids of settlements) are auditable operations: each correction is a
   new **expense revision** (old ones kept), with optimistic `expectedRevision`; nothing is edited in place; after a
   later settlement a correction needs its own permission (Q-SPL-4).
7. Every write takes the **ledger row lock** (`SELECT … FOR UPDATE`, SQLite: write-lock touch) inside one write unit
   (transaction-contract runner), so two concurrent settlements cannot both pass the pending check (P-05); balance
   checks read the materialised rows with locking reads, never a stale snapshot.
8. Access through the house pattern: `SplitKitAccessCheckerInterface` (`can()` / `canForActor()`), voter attributes
   `SPLIT_*`, `SPLIT_ACCESS_CHECK` event, deny by default; default policy = active members only, settlements by a
   party only.
9. GDPR: member erasure **anonymises** (pseudonymous member ref, label removed, actor refs replaced) and keeps every
   amount so the ledger still balances; ledger purge deletes everything in chunks.
10. House bars from the first PR: REQ-ARCH-001 / 002, REQ-RUNTIME-002 / 003 / 004, REQ-SEC-006, REQ-UI-002 / 003
    (0.2), 7 locales, PHPStan max, 100 % coverage, MySQL 8.4 + 9.x / MariaDB / PostgreSQL / SQLite;
    **0.1.0 = domain + application + storage + console**, **0.2.0 = UiKit pages + JSON API** (Q-SPL-1).

## Sources read for this contract

| Source | Version read | What was read |
|---|---|---|
| First consumer app | Product and architecture notes, acceptance tests P-04 / P-05, OpenAPI (expenses, balances, settlements) | Rules, access table, ledger lock, API shapes |
| open-fairshare | README, expense splitter, balance calculator, settlement controller, GDPR notes | Current algorithms and their rounding, parsing and concurrency gaps |
| House rules | `BUNDLES_FULL_SPECS_DETAILS.md`, `BUNDLES_FIX_RULES.md` | REQ-ARCH-001 (rule 3 strict), REQ-ARCH-002, REQ-RUNTIME-002 / 003 / 004, REQ-SEC-006, REQ-UI-002 / 003, public API path rule |
| Format template | SeedKitBundle contract | Section shape, access pattern, storage-by-DBAL pattern, phases, answers section |
| Libraries / bundles | transaction-contract `v1.1.0`, transaction-doctrine `v1.10.1`, AuditKit `v2.2.0`, UiKit `v2.81.0`, FormKit `v2.25.1`, DoctrineDeadlockRetry `v3.2.0` | Write units + replay, `CommitLedger`, `ConflictCode`; `ActionLogRecorderInterface::record()`; deadlock-retry superseded here by write units |
| CurrencyKitBundle contract | CurrencyKitBundle `docs/CONTRACT.md` | `CurrencyCatalogueInterface::minorUnits()` (ISO exponent): optional bridge for the exponent and for display conversion only |

## 0. Findings that shaped the contract

| # | Finding | Effect |
|---|---|---|
| F1 | Under MySQL / MariaDB `REPEATABLE READ`, a plain `SELECT` after the ledger lock can still read the snapshot taken by an earlier read of the **host's** open transaction, so a sum of expenses could miss a concurrent settlement and two settlements could both pass | Balances are materialised per member (`net_minor`) and read with **locking reads** (`FOR UPDATE`) after the ledger lock; locking reads always see the latest committed rows. No check is based on a non-locking read (§9.2) |
| F2 | "Minimise transfer count" is NP-hard in general (zero-sum partition); open-fairshare uses a greedy pass with ties by collection order | Exact algorithm for ≤ `transfers.exact_max_members` (default 12, max 16) non-zero balances, deterministic greedy above, `minimal` flag in the result (§8, Q-SPL-2) |
| F3 | open-fairshare percentage / shares: each part rounded, the **last** member takes the difference (can be off by several units, negative with bad weights); percentages are not checked to sum 100; equal leftovers follow input order | Largest-remainder rounding, weights validated (percentage = 10 000 bp exactly), ties by member id, result independent of input order (§7) |
| F4 | "Stable order of ID" (P-04) depends on how ids are written: a host may store UUIDs as `BINARY(16)`; the bundle sees strings | Member refs are exact strings (REQ-SEC-006); order = byte order of the ref; docs require the canonical lowercase hyphenated UUID, whose byte order equals the `BINARY(16)` order (§5.1, Q-SPL-5) |
| F5 | "No silent edit after settlement" vs a host API `PUT /expenses/{id}` with `If-Match` | PUT maps to `correctExpense(expectedRevision)` creating a revision; the old revision stays readable; a correction after a later settlement needs `SPLIT_EXPENSE_CORRECT_SETTLED` (Q-SPL-4) |
| F6 | Idempotency (Q-06, P-05) must hold even when the retry arrives after the pending amount is already 0 | The idempotency record is written in the **same transaction** as the settlement and checked **first** under the ledger lock; replay returns the stored result before any business check (§9.3) |
| F7 | Erasing a member must not break the ledger (shared entries needed to balance the ledger are anonymised, not deleted) | Facts reference the bundle's internal member id, never the host ref; erasure swaps the host ref for a pseudonym and drops the label; amounts untouched (§13) |
| F8 | A host purge (e.g. 30 days after a plan ends) must remove the whole ledger, possibly thousands of rows | `purgeLedger()` deletes in keyset chunks of 500, one write unit each, ledger row last; resumable (§9.4) |
| F9 | open-fairshare parses amounts with `(int) round((float) $x * 100)` and assumes 2 decimals for every currency | `MinorAmountParser` (string → int, locale decimal separator, exponent of the ledger currency, no float) shipped in Domain (§6) |
| F10 | The first consumer's API had no endpoint to void a mistaken settlement, and balances carried no revision / ETag | Bundle offers `voidSettlement` and a ledger revision (§19) |

## 1. Purpose and non-goals

**Purpose.** Give any Symfony app the accounting core of "who paid what, who owes whom": record shared expenses,
split them exactly, show balances and a short list of transfers, and record payments made elsewhere, with correct
results under concurrent requests and retries. First hosts: a DDD app on MySQL 9.7 and open-fairshare (standard
Symfony, MySQL).

**Non-goals (0.x):**

- No payment execution, no bank / card / PSP integration, no money movement: settlements are records of payments made
  outside the app.
- No users, groups, invitations or plans: the host owns them and passes opaque ids.
- No multi-currency ledgers, no exchange rates inside a ledger (CurrencyKit only as optional display conversion).
- No receipts / attachments (host or StorageKit; the bundle may store an opaque `externalRef`), no categories in 0.1.
- No recurring expenses, budgets or itemised receipts (later, on demand).
- No notifications (host listens to events: Mercure, push, mail).
- Docs describe what the bundle does; they never compare it with or cite other products.

## 2. Package

| Item | Proposal |
|---|---|
| Name | `SplitKitBundle`, Composer `nowo-tech/split-kit-bundle`, GitHub `nowo-tech/SplitKitBundle` (public, MIT) |
| Namespace / class | `Nowo\SplitKitBundle` / `NowoSplitKitBundle`; config root `nowo_split_kit`; Twig `@NowoSplitKit`; translation domain `NowoSplitKitBundle` (en, es, ca, eu, gl, fr, pt); routes `nowo_split_kit_*` |
| PHP / Symfony | `>=8.2 <8.6`; `^7.4 \|\| ^8.0` (CI 7.4, 8.1, 8.2 — 8.2 is stable and used by the first consumer); demos Symfony 7.4 + 8.2 on FrankenPHP worker, MySQL |
| Runtime deps | `symfony/{framework-bundle,config,dependency-injection,http-kernel,console,uid,clock,event-dispatcher}`, `doctrine/dbal ^3.8.2 \|\| ^4.0`, `doctrine/doctrine-bundle`, `doctrine/orm` (read-only mapping of bundle tables), `nowo-tech/transaction-contract ^1.1`, `nowo-tech/transaction-doctrine ^1.10` (write units, `CommitLedger`, `ResetBetweenAttemptsInterface`, 409 responder), `psr/log`, `psr/clock`, `ext-json` |
| Suggest | `symfony/security-bundle` (voter, UI), `nowo-tech/ui-kit-bundle` + `nowo-tech/form-kit-bundle` (UI, latest minors at build time), `nowo-tech/audit-kit-bundle` (audit bridge), `nowo-tech/currency-kit-bundle` (exponent + display conversion bridge), `symfony/scheduler` (idempotency purge) |
| Not used | `nowo-tech/doctrine-deadlock-retry-bundle` (transaction-doctrine write units already replay deadlocks); `brick/math` (integers are enough: bounds in §7.6 keep every product below 2^63); no own TypeScript in 0.x |
| First tag | 0.1.0 after S1 and an immediate security audit (money + permissions); 1.0.0 after `bundle-req-audit` 100 % and SEC-004 |

## 3. Shape

```
                                Host (DDD app, open-fairshare, any Symfony app)
  ports (host implements / may replace) ───────────────────────────────────────────────────────────
  SplitKitAccessCheckerInterface · SplitActorResolverInterface · SplitAuditSinkInterface
  CurrencyExponentProviderInterface · SplitKitConfigProviderInterface
  ──────────────────────────────────────────────────────────────────────────────────────────────────
  UI (opt-in, 0.2)                 JSON API (opt-in, 0.2)          Bridges (auto when installed)
    ledger page, expense form,       <prefix>/split/v1/…            AuditKit · CurrencyKit · Scheduler
    settle dialog, history           OpenAPI per version
  Console  nowo:split-kit:{ledger:show,verify,member:erase,ledger:purge,idempotency:purge}
  ──────────────────────────────────────────────────────────────────────────────────────────────────
  Application  SplitOperations (one method per use case, access re-checked per call) · queries
               (balances, transfers, expense history) · IdempotencyGuard · LedgerLock
  Domain       VOs · Splitter · BalanceSheet · TransferPlanner · MinorAmountParser · enums · events · ports
  Infra        DBAL repositories (write units) · read-only Doctrine mapping · collation listener
```

The bundle owns: ledger facts, split maths, balances, transfers, settlement rules, idempotency, locking, audit calls,
console, optional UI and API. The host owns: who the members are, membership changes (it tells the bundle), the
actor, permission mapping, labels it wants to show, notifications, purge timing.

## 4. Layout and architecture rules (REQ-ARCH-001 / 002)

```
src/Domain/            VOs, Splitter, BalanceSheet, TransferPlanner, MinorAmountParser, enums, events,
                       exceptions, ports (SPI)                                              (plain PHP)
src/Application/       SplitOperations, queries, IdempotencyGuard, LedgerLockPort usage    (ports only)
src/Infrastructure/Dbal/        repositories, LedgerLock (FOR UPDATE / SQLite touch), write units,
                                collation listener, reference DDL per platform
src/Infrastructure/Doctrine/    read-only entities + XML mapping + attribute twins
src/Infrastructure/Symfony/     DI, config tree, console, voter, guard, controllers, forms, Twig, API
src/Bridge/{AuditKit,CurrencyKit,Scheduler}/
src/Testing/                    SplitKitAccessCheckerContractTestCase, InMemory ledger store for host unit tests
src/Resources/{config,views,translations}/
```

- Deptrac (house template): Domain, Application, Infrastructure, Bridge, UI,
  DependencyInjection, Testing; strict, `--fail-on-uncovered`. Only allowed `skip_violations`: Application catching
  the transaction-contract conflict type (REQ-ARCH-002 rule 8), with its removal note.
- `tests/Architecture`: no `persist(`, `flush(`, `clear(`, `resetManager(` in `src/`; no Symfony / Doctrine / HTTP
  types in Domain or in any port, event or VO signature (rule 3, no edge exception: controllers turn `Request` into
  input DTOs before calling Application).
- Public surface = interfaces, VOs, DTOs, events, enums, `SplitOperations`; no host entity extends anything.
- Standard host path: zero config (default checker, default actor resolver from the security user, attribute mapping).
  DDD host path: Application calls from the host's own use cases, XML mapping, own checker and actor resolver (§16).

## 5. Domain model (all `final readonly`, validated in the constructor)

### 5.1 Identifiers (REQ-SEC-006: exact, no trimming, no folding)

| VO | Rule |
|---|---|
| `LedgerRef` | Host id of the ledger (a plan UUID, an open-fairshare group id). 1–128 bytes, valid UTF-8, no control / format chars (ZWSP, BOM, bidi), no edge whitespace / NBSP; compared with `===`; unique per bundle install |
| `MemberRef` | Host id of a member (account / membership UUID). Same rules as `LedgerRef`. Docs: hosts with UUIDs pass the canonical lowercase hyphenated form (F4) |
| `ActorRef` | Who performs an operation; same rules; `system` reserved for console without `--actor` |
| `LedgerId`, `MemberId`, `ExpenseId`, `SettlementId` | Bundle UUID v7 (internal ids; returned to the host, usable in URLs) |
| `IdempotencyKey` | `\A[\x21-\x7E]{1,255}\z` (`/D`): printable ASCII, exact |
| `CurrencyCode` | `\A[A-Z]{3}\z` (`/D`), exact (`eur` refused) |
| `MinorUnits` | int 0–3 (ISO 4217 exponent) |
| `Revision` | int ≥ 1 |

### 5.2 Aggregates and facts

| Type | Content |
|---|---|
| `Ledger` | `LedgerId id`, `LedgerRef ref`, `CurrencyCode currency`, `MinorUnits minorUnits`, `LedgerStatus status` (`Open`, `Locked`), `Revision revision` (bumped by every write), `createdAt` |
| `Member` | `MemberId id`, `LedgerId`, `MemberRef ref` (pseudonym after erasure), `?string label` (≤ 120 chars, display only), `MemberStatus` (`Active`, `Left`, `Erased`), `int netMinor` (materialised balance), `joinedAt` |
| `Expense` | `ExpenseId id`, `LedgerId`, `Revision currentRevision`, `ExpenseStatus` (`Active`, `Voided`), `ActorRef createdBy`, `createdAt`, `?voidedAt`, `?ActorRef voidedBy`, `?string voidReason` (≤ 200) |
| `ExpenseRevision` | `ExpenseId`, `Revision no`, `MemberId payer`, `int totalMinor` (1 … `max_amount_minor`), `SplitMode mode`, `list<ShareLine> shares` (member, weight, amountMinor), `?string label` (≤ 200), `?DateString occurredOn` (Y-m-d), `?string externalRef` (≤ 190, opaque), `ActorRef author`, `createdAt` |
| `Settlement` | `SettlementId id`, `LedgerId`, `MemberId from`, `MemberId to`, `int amountMinor` (≥ 1), `?string note` (≤ 200), `ActorRef recordedBy`, `recordedAt`, `SettlementStatus` (`Recorded`, `Voided`), `?voidedAt`, `?voidedBy`, `?voidReason` |
| `IdempotencyRecord` | `LedgerId`, `ActorRef`, `OperationName`, `IdempotencyKey`, `requestHash` (SHA-256 of the canonical input), `resultType`, `resultId`, `resultRevision`, `createdAt` |

### 5.3 Input and output DTOs (Application)

`ExpenseInput { payer: MemberRef, totalMinor: int, mode: SplitMode, participants: list<ParticipantInput>, label?,
occurredOn?, externalRef? }`; `ParticipantInput { member: MemberRef, value?: int }` (`value` = exact minor amount,
basis points or share count; absent for `Equal`). `SettlementInput { from, to: MemberRef, amountMinor: int, note? }`.
Outputs: `ExpenseView` (id, revision, status, payer, total, mode, shares with amounts, label, createdAt; since 0.1.1
`ledgerRevision`, `hasLaterSettlement`, `reasonRequired`),
`BalanceView` (ledger revision, currency, minor units, `list<MemberBalance{member, label, status, netMinor}>`),
`TransferPlan` (§8), `SettlementView` (since 0.1.1 with `ledgerRevision`; one by id: `SplitQueries::settlement()`),
`OperationResult` (id, revision, `replayed: bool`).

### 5.4 Enums

`SplitMode { Equal; Exact; Percentage; Shares }`, `LedgerStatus`, `MemberStatus`, `ExpenseStatus`,
`SettlementStatus`, `SplitAction` (§11.1), `OperationName { CreateExpense; CorrectExpense; VoidExpense;
RecordSettlement; VoidSettlement }`, `Channel { Http; Api; Console; Host }`.

### 5.5 Exceptions (`Domain\Exception`, base `SplitKitException`) and codes

| Code | Exception | When | HTTP (UI / API) / console |
|---|---|---|---|
| `SPLIT_001` | `LedgerNotFoundException` | Unknown ledger ref, or not visible to the actor | 404 / 2 |
| `SPLIT_002` | `UnknownMemberException` | Payer / participant / party not a member of the ledger, or `Left` / `Erased` where `Active` is required | 422 / 2 |
| `SPLIT_003` | `InvalidSplitException` (`rule`: `no_participants`, `duplicate_participant`, `exact_sum_mismatch`, `percent_sum_not_10000`, `zero_total_weight`, `negative_value`, `value_not_allowed`, `too_many_participants`) | Split input invalid (P-04 "reparto manual inválido recibe 422") | 422 / 2 |
| `SPLIT_004` | `AmountOutOfRangeException` | Total or settlement ≤ 0 or above `max_amount_minor`; parse errors of `MinorAmountParser` | 422 / 2 |
| `SPLIT_005` | `StaleRevisionException` | `expectedRevision` (expense or ledger) ≠ current | 412 when the precondition came from `If-Match`, else 409 domain conflict (no `X-Conflict-Code`) / 3 |
| `SPLIT_006` | `AlreadyVoidedException` | Correct / void a voided expense, void a voided settlement | 409 domain / 3 |
| `SPLIT_007` | `SettlementExceedsPendingException` | Amount > pending of the pair, or nothing pending (params: `pendingMinor`) | 422 / 2 |
| `SPLIT_008` | `IdempotencyKeyReusedException` | Same (ledger, actor, operation, key) with a different request hash | 422 / 2 |
| `SPLIT_009` | `LedgerLockedException` | Write on a `Locked` ledger (e.g. a finished plan) | 409 domain / 3 |
| `SPLIT_010` | `CurrencyChangeRefusedException` | Change currency / exponent of a ledger with facts | 409 domain / 3 |
| `SPLIT_011` | `MemberHasBalanceException` | `leaveMember` with `netMinor ≠ 0` when `members.leave_requires_zero` | 409 domain / 3 |
| `SPLIT_012` | `SamePartyException` | Settlement `from === to` | 422 / 2 |
| `SPLIT_013` | `LedgerInvariantBrokenException` | Σ net ≠ 0 after a write (bug guard: rollback, logged `critical`) | 500 / 1 |
| `CONFLICT_001` / `CONFLICT_002` | transaction-doctrine `ConcurrencyConflict` | Deadlock / lock wait after replays; nothing / something committed | 409 + `X-Conflict-Code` (+ `Retry-After` for 001) / 5 |
| `ACCESS_001` / `ACCESS_002` | guard | Hidden (404) / forbidden (403) | 404 / 403 / 4 |

Messages are static translation keys with scalar params; never labels, notes or refs in exception messages or logs.

## 6. Money and rounding rules

- One currency per ledger; `currency` and `minorUnits` fixed at creation (`minorUnits` from the host, validated
  0–3, cross-checked by the CurrencyKit bridge when installed: `CurrencyCatalogueInterface::minorUnits()`); changeable
  only while the ledger has no expense and no settlement (`SPLIT_010`).
- All amounts are PHP `int` in minor units. Bounds: `max_amount_minor` default 99 999 999 999 (≈ 10⁹ units at 2
  decimals), hard ceiling 999 999 999 999; database `BIGINT`. DBAL values read as strings are converted with a strict
  digit check (no silent overflow).
- `MinorAmountParser::parse(string $input, MinorUnits $exp, DecimalStyle $style): int`: accepts `\A\d{1,15}([.,]\d{1,exp})?\z`
  with the separator given by the host locale (es: `,`), no thousands separators, no sign, no exponent; `"100,01"`
  with exp 2 ⇒ `10001`; `"100,015"` ⇒ `SPLIT_004` (never rounds input). `MinorAmountFormatter` for display (ICU via
  the host; Twig filter `split_money` in the UI).
- Sum rule: for every revision Σ shares = total (constructor invariant of `ExpenseRevision`).

## 7. Split algorithm (`Domain\Splitter`, pure, deterministic)

Input: total `T` (≥ 1), mode, participant list. Common steps:

1. Reject an empty list (`no_participants`), duplicates by exact `MemberRef` (`duplicate_participant`), more than
   `max_participants` (default 200), unknown or non-`Active` members (`SPLIT_002`).
2. Sort participants by `MemberRef` **byte order** (`strcmp`); input order never matters.
3. Compute parts as below; the result lists every participant with weight and amount (amount may be 0 in
   exact / percentage / shares modes when the weight is 0).

### 7.1 Equal

`n` participants, `base = intdiv(T, n)`, `r = T mod n`; the first `r` participants in id order get `base + 1`, the
rest `base`. `value` must be absent (`value_not_allowed`).

### 7.2 Exact

Each `value` is an int ≥ 0 (`negative_value`), at least one > 0, Σ values = T exactly, else `exact_sum_mismatch`
(params: `sumMinor`, `totalMinor`). No rounding.

### 7.3 Percentage (basis points, Q-SPL-9)

Each `value` is an int in basis points (1 bp = 0.01 %), 0–10 000; Σ = 10 000 exactly, else `percent_sum_not_10000`.
Then the **largest-remainder** rule (§7.5) with `D = 10 000`.

### 7.4 Shares

Each `value` is an int 0–10 000 (share count); `D = Σ values` must be > 0 (`zero_total_weight`). Then §7.5.

### 7.5 Largest-remainder rule (percentage and shares)

For each participant `i`: `q_i = intdiv(T × w_i, D)`, `rem_i = (T × w_i) mod D`. `L = T − Σ q_i` (0 ≤ `L` < number
of participants with `w_i > 0`). Sort participants by (`rem_i` descending, `MemberRef` byte order ascending) and give
`+1` to the first `L`. Properties: Σ = T, every part ≥ 0, each part within 1 unit of its exact value, a participant
with weight 0 gets 0, the result is a pure function of (T, set of (member, weight)). Equal is the special case of all
weights 1 (same result as §7.1).

### 7.6 Overflow bounds

`T ≤ 999 999 999 999` (< 2^40) and `w ≤ 10 000` (< 2^14) ⇒ `T × w < 2^54`; `D ≤ 200 × 10 000`. All integer maths in
PHP `int`, PHPStan rule forbids `float` in `Domain\`.

### 7.7 Worked examples

| Case | Input | Parts (participants in id order) |
|---|---|---|
| **P-04** | T = 10001 (100,01 €), equal, members a < b < c | 10001 = 3 × 3333 + 2 ⇒ a 3334, b 3334, c 3333 (Σ 10001) |
| Equal, 7 | T = 1000, 7 members | 142 × 7 = 994, r = 6 ⇒ six × 143, last 142 |
| Exact invalid | T = 5000, values 2000 + 2000 | `SPLIT_003 exact_sum_mismatch` (4000 ≠ 5000) ⇒ 422 |
| Percentage | T = 1000, a 3333 bp, b 3333 bp, c 3334 bp | q = 333, 333, 333 (rem 3000, 3000, 4000), L = 1 ⇒ c gets it: 333, 333, 334 |
| Percentage ties | T = 1, a 5000 bp, b 5000 bp | q = 0, 0, rem 5000 both, L = 1 ⇒ a (lower id): 1, 0 |
| Shares | T = 100, a 2, b 1 (D = 3) | q = 66 (rem 2), 33 (rem 1), L = 1 ⇒ a: 67, 33 |
| Payer not participating | d pays T = 9000 for a, b, c equal | a, b, c 3000 each; d's share 0 |

## 8. Balances and suggested transfers

### 8.1 Balance

For each member `m` of a ledger, over **active** expenses (current revision) and **recorded** settlements:

`net(m) = Σ total(expenses paid by m) − Σ share(m) + Σ settlements sent by m − Σ settlements received by m`

Positive = the group owes `m`; negative = `m` owes. Invariant: Σ net = 0 (each expense adds T to the payer and
removes Σ shares = T; each settlement adds and removes the same amount). The bundle keeps `net_minor` per member,
updated by deltas in the same write unit as the fact (create: apply; correct: reverse old revision, apply new; void:
reverse; settlement: from += a, to −= a), and checks Σ = 0 over the locked member rows before commit (`SPLIT_013`).
`nowo:split-kit:verify [ledger]` recomputes from facts and reports / repairs drift (repair = one write unit per
ledger, audited).

P-04 continued (a paid): net a = 10001 − 3334 = +6667, b = −3334, c = −3333; Σ = 0.

### 8.2 Suggested transfers (`Domain\TransferPlanner`, pure)

Input: list of (member, net ≠ 0), sorted by `MemberRef` byte order; `k` = its length. Output `TransferPlan {
algorithm, minimal: bool, list<Transfer{from, to, amountMinor}> }`, transfers sorted by (`from` ref, `to` ref).

**A. `sk-min-1` (exact), when `k ≤ transfers.exact_max_members` (default 12, max 16).** The minimum number of
transfers is `k − g`, where `g` is the largest number of disjoint zero-sum subsets covering all members.
1. Index members `0 … k−1` in id order; `sum[mask]` = Σ net of the members in `mask`.
2. `dp[0] = 0`; for `mask = 1 … 2^k − 1` ascending: `dp[mask] = max over i ∈ mask of dp[mask \ {i}]`, plus 1 when
   `sum[mask] = 0`; `pick[mask]` = the **lowest** `i` reaching the max.
3. From the full mask, remove `pick[mask]` repeatedly; the reversed removal sequence is an ordering of members whose
   zero-sum prefixes cut it into `g = dp[full]` groups.
4. Inside each group run the greedy B.2 (a zero-sum group of size `s` yields ≤ `s − 1` transfers). `minimal = true`.
   Cost: `2^k × k` steps (k = 12: 49 152; k = 16: ≈ 1 M, < 100 ms in PHP; arrays as `SplFixedArray`).

**B. `sk-greedy-1`, when `k` is larger.**
1. Exact pairs: debtors by (|net| desc, ref asc); for each, the creditor with the same amount and the lowest ref not
   yet used ⇒ one transfer, both removed.
2. Repeat: debtor with the largest debt (ties: lowest ref) pays the creditor with the largest credit (ties: lowest
   ref) `min(debt, credit)`; remove members that reach 0. At most `k − 1` transfers. `minimal = false`.

Examples: P-04 ⇒ b → a 3334, c → a 3333. Balances a +3000, b −1000, c −2000, d +500, e −500 ⇒ groups {d, e},
{a, b, c} ⇒ e → d 500, b → a 1000, c → a 2000 (3 transfers = k − g = 5 − 2). Golden vectors (≥ 40 cases incl.
k = 16 random seeds, all ties) in `tests/` and `docs/ALGORITHMS.md`, so another implementation (JS in a PWA) can match.

### 8.3 Pending amount of a pair (Q-SPL-3)

`pending(from, to) = min(max(0, −net(from)), max(0, net(to)))`. A settlement may record `1 … pending`. It never
turns a debtor into a creditor or the reverse, so no sequence of accepted settlements can over-settle the ledger.
It is independent of the suggested transfers (a member may pay any creditor, e.g. the payer of the last dinner).

## 9. Write semantics, locking and idempotency (REQ-RUNTIME-003)

### 9.1 Write units

Every operation in `SplitOperations` runs as one write unit through the transaction-contract runner on
`doctrine.connection` (transaction-doctrine `forConnection()` default; replay ×3 on deadlock / lock wait /
serialization failure with full jitter; `ResetBetweenAttemptsInterface`, actor re-resolved per attempt). Steps:

1. Access check (`can()` / `canForActor()`), input validation and split maths **before** the unit (pure, no I/O).
2. Unit: **lock** the ledger row → idempotency lookup (§9.3) → load and lock the rows it needs (members of the
   operation, expense head) with locking reads in id order → business checks → inserts / updates → bump
   `ledger.revision` and the expense revision → Σ net check → insert the idempotency record → commit.
3. After commit: events (§12), audit (§12.3). No I/O inside the unit.

The bundle never touches any EntityManager. A host transaction already open ⇒ the unit is a savepoint (PostgreSQL:
rolled back to it before rethrow); `CommitLedger` watermark decides `CONFLICT_001` vs `CONFLICT_002`.

### 9.2 Ledger lock

| Platform | Lock statement |
|---|---|
| MySQL 8.4 / 9.x, MariaDB 11.4 | `SELECT id, revision, status FROM nowo_split_ledger WHERE id = ? FOR UPDATE` (PK lookup: record lock, no gap lock) |
| PostgreSQL 16+ | same `FOR UPDATE` |
| SQLite (tests / single node) | `UPDATE nowo_split_ledger SET revision = revision WHERE id = ?` as the first statement (takes the database write lock; `busy_timeout` 5 s) |

All later reads that feed a check (member `net_minor`, expense head `current_revision`, idempotency record, facts,
later settlements) come **after** the ledger lock and read rows that are only ever written under the same lock (F1).

- **Own transaction** (the unit is not nested): on MySQL / MariaDB the write runner starts it at **READ COMMITTED**
  (`SET TRANSACTION ISOLATION LEVEL READ COMMITTED`, next transaction only), and the reads are **plain reads**: they see
  the latest committed rows and lock nothing. A locking read would lock every row its index scan touches (also at
  READ COMMITTED) and, under REPEATABLE READ, the gaps around a lookup that finds nothing (a new idempotency key, a
  ledger without facts), so writers of **other ledgers** would wait for the unit. PostgreSQL and SQLite behave the same
  way (no gap locks; SQLite serialises writers).
- **Nested in a host transaction**: the unit keeps the host's isolation level, and the reads are **locking reads**
  (`FOR UPDATE`) because a plain read could see the host's older REPEATABLE READ snapshot. Under REPEATABLE READ they
  may take gap locks that make writers of other ledgers wait until the host commits: correct, only slower. Hosts that
  call the bundle inside long transactions should run them at READ COMMITTED.

Lock wait bounded by the connection's `innodb_lock_wait_timeout` / `lock_timeout` (docs recommend ≤ 5 s); one ledger
per unit, so no cross-ledger lock order is needed.

### 9.3 Idempotency (Q-06, P-05)

- Key = (ledger, actor, operation, `IdempotencyKey`), unique index. Required for `RecordSettlement` (config
  `idempotency.required_for`, default `[record_settlement]`), optional for the other operations.
- Under the ledger lock, **first**: look up the record. Found with the same `requestHash` ⇒ return the stored
  `OperationResult` with `replayed: true` (no access re-check beyond `view`, no business checks, no events, no audit
  of a second write). Found with another hash ⇒ `SPLIT_008`. Not found ⇒ run the operation and insert the record in
  the same transaction.
- `requestHash` = SHA-256 over canonical JSON of the validated input (refs, amounts, mode, sorted participants,
  label, note). Two concurrent requests with the same key serialise on the ledger lock: the second one replays.
- Retention: lifetime of the ledger by default (Q-SPL-7); removed by `purgeLedger` and, for the erased actor, by
  `eraseMember`.

### 9.4 Write-path table (docs/CONCURRENCY.md)

| Write path | Unit | Control | Conflict answer |
|---|---|---|---|
| Create / close / lock / unlock ledger | 1 | Unique `ledger_ref`; insert + catch violation ⇒ return existing (`ensureLedger` idempotent) | `CONFLICT_001` |
| Ensure / rename / leave member | 1 | Ledger lock; unique `(ledger_id, member_ref)` | `CONFLICT_001`; `SPLIT_011` |
| Create expense | 1 | Ledger lock; idempotency; member rows locked in id order | `CONFLICT_001`; `SPLIT_002/3/4/9` |
| Correct / void expense | 1 | Ledger lock; `expectedRevision` on the locked expense head; idempotency | `SPLIT_005/6/9` |
| Record settlement | 1 | Ledger lock; idempotency first; pending from locked member rows | `SPLIT_007/8/9/12` |
| Void settlement | 1 | Ledger lock; status check on the locked row | `SPLIT_006` |
| Erase member (all ledgers) | 1 per ledger | Ledger lock each, ledgers in id order | replay, then `CONFLICT_002` if some ledgers done (command resumable) |
| Purge ledger | chunks of 500 rows, keyset by id; ledger row last | `status = purging` set first under the lock (reads answer 404) | resumable |
| Verify / repair | 1 per ledger | Ledger lock | — |
| Idempotency purge (if TTL set) | chunks of 500 | Keyset | — |

Real-database CI job "Databases": MySQL 8.4 **and 9.x** (the first consumer runs 9.7), MariaDB 11.4, PostgreSQL 17, DBAL 3 / 4;
SQLite in the unit job. Required check.

## 10. Storage

Bundle-owned tables on the configured connection, written by DBAL inside write units, read-only entities mapped (XML
default + attribute twin) so the host's migrations see them (Q-SPL-8). Prefix `table_prefix` (default `nowo_`).
Collation listener: binary NO PAD (`utf8mb4_0900_bin` / MariaDB `utf8mb4_nopad_bin`) on every ref and key column;
PostgreSQL `text` with `C` collation for sorting refs in SQL (byte order); SQLite `BINARY` (default).

| Table | Columns and keys |
|---|---|
| `nowo_split_ledger` | `id` UUID PK; `ledger_ref` VARCHAR(128) bin UNIQUE; `currency` CHAR(3); `minor_units` SMALLINT; `status` (`open`, `locked`, `purging`); `revision` BIGINT; `created_at`, `updated_at` |
| `nowo_split_member` | `id` UUID PK; `ledger_id` FK; `member_ref` VARCHAR(128) bin; `label` VARCHAR(120) NULL; `status`; `net_minor` BIGINT; `joined_at`, `left_at`, `erased_at`; UNIQUE `(ledger_id, member_ref)` |
| `nowo_split_expense` | `id` UUID PK; `ledger_id` FK; `current_revision` INT; `status`; `created_by` VARCHAR(128) bin; `created_at`; `voided_at`, `voided_by`, `void_reason` VARCHAR(200) NULL; index `(ledger_id, created_at, id)` |
| `nowo_split_expense_revision` | PK `(expense_id, revision)`; `payer_member_id`; `total_minor` BIGINT; `mode`; `label` VARCHAR(200) NULL; `occurred_on` DATE NULL; `external_ref` VARCHAR(190) NULL; `author` VARCHAR(128) bin; `created_at` |
| `nowo_split_expense_share` | PK `(expense_id, revision, member_id)`; `weight` INT; `amount_minor` BIGINT |
| `nowo_split_settlement` | `id` UUID PK; `ledger_id` FK; `from_member_id`, `to_member_id`; `amount_minor` BIGINT; `note` VARCHAR(200) NULL; `recorded_by` bin; `recorded_at`; `status`; `voided_at`, `voided_by`, `void_reason`; index `(ledger_id, recorded_at, id)` |
| `nowo_split_idempotency` | PK `(ledger_id, actor_ref, operation, idem_key)` (bin); `request_hash` BINARY(32); `result_type`, `result_id`, `result_revision`; `created_at` |

- No FK `ON DELETE CASCADE` (purge is explicit and chunked); FKs are declared for integrity on MySQL / PostgreSQL.
- Expense lists use a keyset pager (`created_at`, `id`), 50 per page.

## 11. Access (house pattern, REQ-UI-002 shape) and SPI

### 11.1 Actions and voter attributes

`SplitAction`: `View` (`SPLIT_VIEW`), `CreateExpense` (`SPLIT_EXPENSE_CREATE`), `CorrectExpense`
(`SPLIT_EXPENSE_CORRECT`), `CorrectSettledExpense` (`SPLIT_EXPENSE_CORRECT_SETTLED`, correct or void an expense
created before a still-recorded settlement), `VoidExpense` (`SPLIT_EXPENSE_VOID`), `RecordSettlement`
(`SPLIT_SETTLEMENT_RECORD`), `VoidSettlement` (`SPLIT_SETTLEMENT_VOID`), `ManageMembers`, `ManageLedger`.

### 11.2 Ports

```php
interface SplitKitAccessCheckerInterface
{
    public function canUseArea(?object $user, LedgerRef $ledger): bool;                         // UI only
    public function can(?object $user, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool;
    public function canForActor(ActorRef $actor, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool;
}

interface SplitActorResolverInterface { public function current(): ?ActorRef; }               // default: security user identifier
interface SplitUserActorResolverInterface extends SplitActorResolverInterface                  // 0.1.1, optional: binds a security user
{ public function actorFor(object $user): ?ActorRef; }                                          // to its actor (guard, voter, default checker)
interface SplitAuditSinkInterface { public function record(SplitAuditRecord $record): void; }  // default: PSR-3
interface CurrencyExponentProviderInterface { public function minorUnits(CurrencyCode $c): ?MinorUnits; } // CurrencyKit bridge
interface SplitKitConfigProviderInterface { public function settings(): SplitKitSettings; }   // REQ-RUNTIME-004
```

`SplitSubject` (VO): `?ExpenseId`, `?MemberRef payer`, `?ActorRef createdBy`, `list<MemberRef> participants`,
`?MemberRef from`, `?MemberRef to`, `bool hasLaterSettlement`, `?MemberRef actorMember` (the member whose ref equals
the actor, when any). `?object $user` is typed `object` on purpose (no `UserInterface`, rule 3).

### 11.3 Default policy (`ConfigurableSplitKitAccessChecker`), deny by default

| Action | Default rule |
|---|---|
| View, CreateExpense | Actor is an `Active` member of the ledger (actor ref = member ref, or `actor_member_map` callback) or has a `manager_roles` role |
| CorrectExpense, VoidExpense | Creator or payer, no later settlement; or manager |
| CorrectSettledExpense | Manager only (`manager_roles`, default `[]` = nobody until mapped) (Q-SPL-4) |
| RecordSettlement | Actor is `from` or `to` (payer or receiver) (Q-SPL-6) |
| VoidSettlement | The recorder, within `settlement.void_window` (default PT24H); or manager |
| ManageMembers, ManageLedger | Host only (Application calls from host code with `Channel::Host`) or manager |

Every Application call re-checks access with `canForActor()` (the actor comes from the call or the resolver);
`SPLIT_ACCESS_CHECK` event (`SplitAccessCheckEvent`: action, ledger, subject, actor, channel; `grant()` / `deny()`)
can change the decision; a host may also replace the checker by alias (e.g. an adapter over the host's planning
membership port). Ledger not visible ⇒ `ACCESS_001` (404); visible but action denied ⇒ `ACCESS_002` (403). Console:
granted by default, event dispatched with `Channel::Console`, writing commands require `--actor`.

## 12. Events, audit, console

### 12.1 Events (`Domain\Event`, dispatched after commit, VOs and ids only)

`LedgerCreatedEvent`, `MemberAddedEvent`, `MemberLeftEvent`, `MemberErasedEvent`, `ExpenseRecordedEvent`,
`ExpenseCorrectedEvent` (old and new revision), `ExpenseVoidedEvent`, `SettlementRecordedEvent`,
`SettlementVoidedEvent`, `LedgerBalancesChangedEvent` (ledger ref, revision, member refs whose net changed). All
carry ledger ref, revision, actor ref, channel, occurred-at; never labels or notes. Not dispatched on replay or
rollback. Hosts use them for realtime and push (open-fairshare Mercure / Web Push).

### 12.2 Expense history

`ExpenseHistoryQuery` returns every revision (who, when, payer, total, shares, label) plus void data; the UI shows it
as a timeline. Corrections and voids require an optional `reason` (`audit.require_reason_after_settlement: true`
makes it mandatory for `CorrectSettledExpense`).

### 12.3 Audit

`SplitAuditSinkInterface::record(SplitAuditRecord)` (VO: operation, ledger ref, ids, revision, amounts, actor,
channel, outcome, replayed flag). Default sink: PSR-3 channel `split_kit` at `notice`. AuditKit bridge (auto when
`ActionLogRecorderInterface` exists): `record()` + flush **after** the commit, outside any bundle unit. Audited: every
write (create, correct, void, settle, void settlement, member erase, ledger purge, verify repair); not reads. No
labels, notes or member labels in audit context (amounts and ids only).

### 12.4 Console (`nowo:split-kit:*`)

| Command | Purpose | Exit codes |
|---|---|---|
| `ledger:show <ledgerRef>` | Balances + transfers (`--format=table\|json`) | 0, 2 |
| `verify [ledgerRef]` | Recompute balances from facts; `--repair --actor=` fixes drift (audited) | 0 ok, 8 drift found, 1 |
| `member:erase <memberRef>` | Erasure in every ledger (§13), `--yes`, `--actor` | 0, 1, 6 partial (resumable) |
| `ledger:purge <ledgerRef>` | Chunked delete, `--yes`, `--actor` | 0, 1, 6 partial |
| `idempotency:purge` | Only when a TTL is configured | 0, 1 |

## 13. Privacy (GDPR, Q-SPL-10)

- Personal data held: member refs (host account ids, pseudonymous), member labels (names), actor refs, free text
  (expense labels, notes, reasons). Amounts are not deleted on erasure: they are shared records needed by the other
  members (shared entries needed to balance the ledger are anonymised, not deleted).
- `eraseMember(MemberRef)` (all ledgers) / `eraseMemberInLedger()`: `member_ref` ⇒ `erased:` + UUID v7 (unique,
  unlinkable), `label` ⇒ NULL (UI shows "Former member"), status `Erased`; `created_by`, `author`, `recorded_by`,
  `voided_by` equal to the actor ⇒ the same pseudonym; idempotency rows of the actor deleted; `net_minor`, shares,
  settlements unchanged; `MemberErasedEvent` (pseudonym only). Free text written by the member stays (shared record);
  `redactText(ledger, ExpenseId|SettlementId)` lets a manager or the host blank a label / note (audited).
- An erased member keeps its balance; other members can still record settlements with it (shown as "Former member");
  it cannot be a new payer or participant.
- `purgeLedger(LedgerRef)` deletes everything of the ledger (e.g. a host purge 30 days after a plan ends).
- Export (Art. 15 / 20): `exportMemberData(MemberRef)` returns ledgers, shares, settlements and texts of that member
  as an array for the host's DSAR file.
- Logs and events never carry labels or notes; `docs/PRIVACY.md` lists all of this.

## 14. Optional UI (0.2.0; UiKit + FormKit, REQ-UI-001 / 003, REQ-DEMO-014 / 015)

Mounted by the host under its own path with `{ledgerRef}` (e.g. `/plans/{planId}/expenses`, open-fairshare
`/groups/{id}/split`); route names `nowo_split_kit_*`; container parameter `nowo_split_kit.ui_paths`.

| Route (under the mount) | Page |
|---|---|
| `GET /` | `ShowPage`: balances (tabular figures, sign as text "owes" / "is owed"), suggested transfers with *Record payment* buttons, expenses (keyset list), settlements |
| `GET\|POST /expenses/new`, `/expenses/{id}/edit` | FormKit: label, amount (locale input via `MinorAmountParser`), payer, mode, participants with values; live per-participant preview (server-rendered on change, no own JS); edit posts `expectedRevision` |
| `GET /expenses/{id}` | Revision timeline, *Void* (UiKit confirm, reason) |
| `GET\|POST /settlements/new?from=&to=&amount=` | UiKit dialog prefilled from a suggestion; idempotency key = hidden UUID per form render |
| `POST /settlements/{id}/void` | UiKit confirm |

Phone first, axe clean, 7 locales, branded 409 page; FormKit forms; CSRF on every POST.

## 15. Optional JSON API (0.2.0; public API path rule)

`<prefix>/split/v1/ledgers/{ledgerRef}/…` (prefix configurable, Beacon convention `/api`), OpenAPI 3.1 shipped per
version, session or host-authenticated firewall, CSRF for session clients (REQ-SEC-005).

| Method + path | Body / headers | Answer |
|---|---|---|
| `GET /balances` | — | `{ledgerRevision, currency, minorUnits, balances:[{memberRef, netMinor, status}], suggested:{algorithm, minimal, transfers:[{fromRef, toRef, amountMinor}]}}` + `ETag: "L<rev>"` |
| `GET /expenses`, `GET /expenses/{id}` | cursor | `ExpenseView` (+ `ETag: "E<rev>"`) |
| `POST /expenses` | `ExpenseInput` (`mode: equal\|exact\|percentage\|shares`), optional `Idempotency-Key` | 201 `{id, revision}` (replay: same 201 body + `Idempotent-Replayed: true`) |
| `PUT /expenses/{id}` | `ExpenseInput`, **`If-Match` required** | 204 + new ETag; 412 stale |
| `DELETE /expenses/{id}` | `If-Match`, optional `{reason}` | 204 (void) |
| `POST /settlements` | `{fromRef, toRef, amountMinor, note?}`, **`Idempotency-Key` required** | 201 `{id}`; 422 `SPLIT_007` with `pendingMinor` |
| `POST /settlements/{id}/void` | optional `{reason}` | 204 |

Errors: RFC 9457 problem JSON with `code` (`SPLIT_0xx`, `CONFLICT_00x`, `ACCESS_00x`) and `X-Conflict-Code` for
lock conflicts. The shapes are a superset of the first consumer's `ExpenseInput` / `Expense` / `Transfer` (its `custom` =
`exact`).

## 16. Configuration tree

```yaml
nowo_split_kit:
    doctrine:
        connection: default
        table_prefix: nowo_
        mapping: attribute                  # attribute (standard) | xml (DDD)
    transaction:
        runner: null                        # TransactionRunnerInterface id; default transaction-doctrine forConnection()
        max_replays: 3
        conflict_status: 409                # 409 | 503
    limits:
        max_amount_minor: 99999999999       # ≤ 999999999999
        max_participants: 200
        max_members_per_ledger: 500
    transfers:
        exact_max_members: 12               # 0..16; 0 = greedy only
    settlement:
        cap: pending_pair                   # Q-SPL-3
        void_window: PT24H
    members:
        leave_requires_zero: true
    idempotency:
        required_for: [record_settlement]
        ttl: null                           # null = lifetime of the ledger (Q-SPL-7); or ISO 8601 duration ≥ P30D
    audit:
        auditkit: true
        require_reason_after_settlement: true
    security:
        manager_roles: []
        access_checker: null                # SplitKitAccessCheckerInterface id
        allow_unauthenticated: false        # demos only
    actor_resolver: null                    # SplitActorResolverInterface id
    ui:     { enabled: false }
    api:    { enabled: false, prefix: /api }
```

Strict tree (REQ-SF-006). REQ-RUNTIME-004: `limits.*`, `transfers.exact_max_members`, `settlement.void_window` and
`idempotency.ttl` are served by `SplitKitConfigProviderInterface` (default: this config; InstanceSettings when the
host opts in), clamped and validated by the bundle; `doctrine.*`, `security.*`, `ui.enabled`, `api.enabled` are
env-only / compile-time.

## 17. Worker mode (FrankenPHP, kernel reset false; REQ-RUNTIME-002)

- Services hold configuration only; Splitter, BalanceSheet, TransferPlanner are pure and stateless; no ledger, actor
  or locale in properties or statics; DP arrays are local to the call.
- Settings provider read per operation (or versioned cache); no request memo.
- Tests: 300 requests in one kernel across two ledgers and two actors (no cross-request leak, flat memory); Igor +
  `phpstan-frankenphp` clean.

## 18. Standard vs DDD host (REQ-ARCH-001)

| Topic | Standard Symfony host (open-fairshare) | DDD / hexagonal host |
|---|---|---|
| Calls | Controllers call `SplitOperations`, or use the 0.2 UI / API | The host's Expenses Application layer calls `SplitOperations` behind its own `PlanLedgerPort`; domain free of the bundle |
| Ids | Entity ids as refs | Plan UUID = `LedgerRef`, membership / account UUID = `MemberRef` (canonical lowercase) |
| Access | Default checker + `manager_roles` | Own checker adapter over Planning membership; `ManageMembers` from host use cases |
| Storage | Default connection, attribute mapping | XML mapping, same or separate connection |
| Events | Symfony dispatcher | Mapped to the host's outbox / bus |

Both kinds run the same functional suite (standard fixture: attribute mapping, default checker; DDD fixture: XML
mapping, second connection, custom checker and resolver).

## 19. Integration sketches (informative)

**DDD host (the first consumer).** Its expenses context keeps a plan ledger as its own concept and implements it with
SplitKit: plan created ⇒ `ensureLedger(planId, EUR, 2)`; participant accepted ⇒ `ensureMember`; plan finished ⇒
`lockLedger`, reopened ⇒ `unlockLedger`; purge ⇒ `purgeLedger`; account deletion ⇒ `eraseMember`. Its HTTP API stays
its own adapter calling the Application layer (the bundle API is not mounted); `custom` ⇒ `exact`; `If-Match` ⇒
`expectedRevision`; `Idempotency-Key` ⇒ settlement key. P-04 and P-05 map to the bundle's golden vectors and
two-connection tests; the host keeps its own HTTP tests.

**open-fairshare.** Could replace `ExpenseSplitter`, `BalanceCalculator`, `ExpenseShare`, the settlement rules of
`SettlementController` (float parsing, no cap, no idempotency, no lock, hard delete) and in-place expense edits. One
ledger per `ExpenseGroup` (ref = group id, currency of the group with its real exponent), members = `GroupMember`
ids, label from the encrypted display name kept host-side (`label` NULL in the bundle if the host prefers its
encrypted copy). Migration: an import operation (0.3.0) writes historical expenses as **exact** splits with the stored
`owedCents`, so balances stay identical to the cent, then a `verify`. Receipts, categories, Mercure and push stay in
the app, driven by bundle events.

## 20. Phases

| Slice | Version | Content | Audit |
|---|---|---|---|
| S0 scaffold | `main`, no tag | Composer, Docker (MySQL 8.4 + 9.x, MariaDB 11.4, PostgreSQL 17), Makefile + release-check, CI SF 7.4 / 8.1 / 8.2 × DBs × DBAL 3/4, PHPStan max, Igor, Rector, PER-CS, Deptrac, coverage 100 %, Spec Kit baseline, Flex recipe, strict config | — |
| **A: core** | **0.1.0** | §5–§13, §16–§18: splitter, balances, transfer planner, parser, operations, locking, idempotency, storage + mapping, access port + voter + event, audit + AuditKit / CurrencyKit bridges, erasure / purge / verify, console, contract test kit, minimal demo (UiKit page listing balances), 7 locales | **Immediate** (money, permissions, concurrency) |
| **B: UI + API** | **0.2.0** | §14 pages, §15 API + OpenAPI, e2e Playwright, WebP screenshots | **Immediate** (new write surface) |
| C | 0.3.0 | Import operation for existing ledgers (open-fairshare), categories (`category` key), `redactText` UI, CSV export of a ledger | Batched |
| Later | 0.4+ | Multi-currency ledgers (per-expense currency + fixed rate), recurring expenses, itemised receipts, CurrencyKit display totals | Immediate (money) |
| 1.0.0 | after the first consumer's integration and the open-fairshare migration | `bundle-req-audit` 100 %, SEC-004 | Immediate |

The first consumer can integrate on 0.1.0.

## 21. Test strategy (PHPUnit, 100 % PHP coverage, PHPStan max, real databases)

- **Unit / property:** VOs (exact refs: `Bob`, `bób`, `bob `, NBSP, ZWSP, NFC / NFD, `eur`); parser table (`100,01`,
  `0,1`, `100,015`, `1.000,00`, `-1`, `1e3`, exp 0 / 3); splitter tables for every mode and rule incl. P-04, plus
  property tests (10 000 random cases per mode): Σ = T, parts ≥ 0, |part − exact| < 1, invariance under input
  permutation, equal ≡ shares of 1; balance invariant Σ = 0 over random fact sequences incl. corrections and voids;
  transfer planner golden vectors, `sk-min-1` optimality checked against brute force for k ≤ 8, determinism (same
  input ⇒ same bytes), k = 16 time budget.
- **Application (SQLite + in-memory):** each operation's checks and codes; idempotent replay returns the original
  result after the pending amount reached 0; key reuse ⇒ `SPLIT_008`; correction before / after settlement with and
  without `SPLIT_EXPENSE_CORRECT_SETTLED`; locked ledger; erasure keeps Σ and balances; purge chunks and resume.
- **Concurrency (two DBAL connections; MySQL 8.4, MySQL 9.x, MariaDB, PostgreSQL):** **P-05**: two settlements of
  the full pending amount at once ⇒ one 201, one `SPLIT_007`, ledger re-read: one settlement, Σ = 0; same key twice
  at once ⇒ one row, both answers equal; host transaction opened with a prior read (REPEATABLE READ snapshot) ⇒ still
  correct (F1); expense correction race with the same `expectedRevision` ⇒ one wins, other `SPLIT_005`; injected
  deadlock ⇒ replay then `CONFLICT_001`; committed-then-conflict ⇒ `CONFLICT_002`; connection usable afterwards.
- **Security:** access matrix (non-member, member, creator, payer, party, manager, custom checker, event deny) ×
  every action ⇒ allow / 403 / 404; look-alike ledger and member refs ⇒ 404 / `SPLIT_002`; CSRF on UI / session API.
- **Worker:** §17; **both host kinds:** §18 fixtures, XML vs attribute schema equality, reference DDL per platform.
- **Demo e2e (0.2):** create expense 100,01 € among three, see 33,34 / 33,34 / 33,33, record partial payment,
  correct, void, phone width.

## 22. Docs set

README (worker banner, both host paths), INSTALLATION (DDL / migrations), CONFIGURATION (settings table, env-only
marks), USAGE (standard + DDD, operations, idempotency, errors), ALGORITHMS (split, largest remainder, balance,
transfers, golden vectors), CONCURRENCY (§9.4), FRANKENPHP-WORKER-AUDIT, SECURITY, PRIVACY, API (0.2, OpenAPI),
ARCHITECTURE (Deptrac), UPGRADING, CHANGELOG, Spec Kit baseline.

## 23. REQ mapping

| REQ | Where |
|---|---|
| ARCH-001 (rules 1–8) | §4, §5, §11.2 (ports with VOs, `object` user), §9.1 (no EM, events after commit), §16, §18 |
| ARCH-002 Deptrac | §4 |
| RUNTIME-002 | §17 |
| RUNTIME-003 | §9, §21 concurrency |
| RUNTIME-004 | §16 (`SplitKitConfigProviderInterface`) |
| SEC-001 / 003 / 004 | docs/SECURITY.md, `.github/SECURITY.md`, immediate audits (§20) |
| SEC-005 CSRF | §14, §15 |
| SEC-006 exact ids | §5.1, §10 collations, §21 |
| UI-001 / 002 / 003 | §11, §14 |
| DEMO-014 / 015, TWIG-* | §14, demo on UiKit + FormKit |
| I18N-001 … 003 | 7 locales, domain `NowoSplitKitBundle` |
| ORM-001 / 002 | §10 (read-only mapping, prefix) |
| API path rule | §15 (`<prefix>/split/v1`, OpenAPI per version) |
| PERF-001 | keyset pagers, materialised balances (O(members) reads), bounded DP |
| OBS-001 | log channel `split_kit`, no texts in logs |
| CS-*, TEST-*, CI-*, DOCS-*, SPECKIT-*, MAKE-*, PKG-*, GIT-* | S0 scaffold; 100 % before every tag |

## 24. Answers

Recorded 2026-12-13 (the owner accepted every recommended option).

| # | Answer |
|---|---|
| Q-SPL-1 | 0.1.0 = domain + application + storage + access port + console + demo (immediate audit); 0.2.0 = UiKit pages + JSON API (immediate audit); 1.0.0 after REQ audit 100 % + SEC-004 |
| Q-SPL-2 | Exact minimum transfers up to 12 non-zero balances (configurable, max 16), deterministic greedy above, `minimal` flag |
| Q-SPL-3 | A settlement is capped at `min(debt of payer, credit of receiver)` |
| Q-SPL-4 | Corrections / voids after a later settlement only as auditable revisions with `SPLIT_EXPENSE_CORRECT_SETTLED` (managers) and a reason; before that the creator or the payer |
| Q-SPL-5 | Leftover units and ties by byte order of the member ref |
| Q-SPL-6 | Only a party (payer or receiver) records a settlement by default |
| Q-SPL-7 | Idempotency records kept for the ledger's life; optional TTL ≥ 30 days |
| Q-SPL-8 | Bundle-owned DBAL tables, read-only Doctrine mapping (attribute default, XML for DDD) |
| Q-SPL-9 | Percentages in basis points, Σ = 10 000, largest remainder |
| Q-SPL-10 | Erasure pseudonymises (ref, actor refs), removes the label and the idempotency rows; amounts and shared free text kept, `redactText` separate |
| Q-SPL-11 | open-fairshare import in 0.3.0, after the first consumer runs on 0.2.0 |
| Q-SPL-12 | Repository created; Packagist registered by the owner before the first tag |

### 0.1.0 deviations from this contract

| Section | Contract text | 0.1.0 | Why |
|---|---|---|---|
| 5.5 | Codes `SPLIT_001`–`013` | Adds `SPLIT_014` invalid value (`field`), `SPLIT_015` ledger full (`max_members_per_ledger`), `SPLIT_016` fact not found (`kind`), `SPLIT_017` idempotency key required | Each is a distinct, documented refusal that had no code; reusing `SPLIT_003` / `SPLIT_001` would hide the cause |
| 9.1 step 1 | Access check before the write unit | Visibility is checked before the unit, and the action is **re-checked inside** the unit after the ledger lock, against the locked rows | A check before the lock can use stale membership, creator or window data (time-of-check / time-of-use); inside the unit it is exact |
| 10 | `request_hash` BINARY(32) | `CHAR(64)` lowercase hex, binary collation | Portable across MySQL / MariaDB / PostgreSQL / SQLite without a binary type mapping; compared with `hash_equals` |
| 9.1 / 9.2 | Locking reads after the ledger lock | Plain reads after the ledger lock in a unit with its own transaction (READ COMMITTED on MySQL / MariaDB); locking reads only when nested in a host transaction | Delta audit QSA-1: locking reads lock every scanned row (and gaps under REPEATABLE READ), which made writers of other ledgers wait; the rows read are only written under the same ledger lock, so a fresh plain read is exact |
| 10 | Expense and settlement columns | Adds `ledger_revision` BIGINT to `nowo_split_expense` and `nowo_split_settlement` | QSA-2: "a settlement recorded after the expense" (Q-SPL-4) compares ledger revisions, never wall-clock times |
| 10 | `result_type` column in `nowo_split_idempotency` | Not stored | The operation column already determines the result type |
| 10 | Revision columns | Adds `reason` VARCHAR(200) NULL to `nowo_split_expense_revision` | Q-SPL-4 requires a reason for settled corrections; it belongs to the revision |
| 10 | PK order `(ledger_id, actor_ref, operation, idem_key)` and `(expense_id, revision)` | `(actor_ref, operation, idem_key, ledger_id)` and `(revision, expense_id)`, each with an index on the ledger / expense id | Doctrine's XML driver always puts association ids last; both mappings must give the same schema (`SchemaTest`) |
| 10 | PostgreSQL `C` collation for sorting refs in SQL | Refs sorted in PHP with `strcmp` | Same byte order without a per-column collation that differs by platform |
| 11.3 | `actor_member_map` callback | Not implemented: actor ref = member ref in the default checker | A host whose actor ids differ from member ids implements its own checker (DDD path); a callback in configuration is not worker-friendly to wire |
| 16 | `transaction.runner`, `transaction.conflict_status` | Not in 0.1 | The runner is internal (transaction-doctrine `forConnection()`); `conflict_status` belongs to the 0.2 API |
| 16 | — | Adds `doctrine.entity_manager`, `audit.sink`, `config_provider`, `scheduler.{enabled,frequency}`; `ui.enabled` / `api.enabled` exist but must stay `false` | Needed for DDD hosts (named manager), custom audit sinks, REQ-RUNTIME-004 and the optional TTL purge; the UI / API keys reserve the 0.2 names |
| 20, 23 | 7 locales | 10 locales (en, es, ca, eu, gl, fr, pt, it, de, nl) | The house translation validator requires the 10 house locales |
| 20 | Demo: UiKit page listing balances | Also forms to add an expense and record a settlement, and Playwright e2e + screenshots | REQ-DEMO-* require an interactive demo with e2e |
