# Security

## Table of contents

- [Scope](#scope)
- [Attack surface](#attack-surface)
- [Threat model](#threat-model)
- [Mitigations](#mitigations)
  - [Access](#access)
  - [Money integrity](#money-integrity)
  - [Concurrency](#concurrency)
  - [Exact identifiers](#exact-identifiers)
  - [Input validation](#input-validation)
- [Secrets and cryptography](#secrets-and-cryptography)
- [Logging](#logging)
- [Permissions and exposure](#permissions-and-exposure)
- [Limits, DoS and timeouts](#limits-dos-and-timeouts)
- [CSRF and admin UI](#csrf-and-admin-ui)
- [Dependency and updates](#dependency-and-updates)
- [Residual risks](#residual-risks)
- [Release security checklist (12.4.1)](#release-security-checklist-1241)
- [Reporting](#reporting)

## Scope

SplitKitBundle 0.1.0: the domain (splitter, balances, transfer planner, money parser), the application services
(`SplitOperations`, `SplitQueries`, `LedgerMaintenance`), the DBAL store and write unit, the access guard / voter /
checker / event, the audit sink and its AuditKit bridge, the CurrencyKit and Scheduler bridges, the console commands
and the contract test kit. The demo (`demo/symfony8`) is illustrative and out of scope for production use.

## Attack surface

| Entry | Who calls it | Trust |
| --- | --- | --- |
| `SplitOperations` / `SplitQueries` with `SplitContext::http()` | Host controllers on behalf of a signed-in user | Untrusted user; every action checked |
| `SplitContext::host()` | Host application code | Trusted for ledger / member management; other actions still checked for the actor |
| Console commands (`SplitContext::console()`) | Operators with shell access | Trusted; deniable by a listener |
| Amount strings (`MinorAmountParser`) | Host forms / clients | Untrusted text |
| Refs, labels, notes, reasons, idempotency keys | Host / user | Untrusted text, length- and charset-checked |

0.1 has no route, controller or public HTTP API of its own.

## Threat model

| Threat | Example | Mitigation |
| --- | --- | --- |
| Reading another group's money | Guessing a ledger ref | Members only; non-members get `ACCESS_001`, worded like a missing ledger |
| Recording a fake payment | bob records "carol paid alice" | Only a party (`from` or `to`) records a settlement (Q-SPL-6) |
| Over-settling | Two "pay all" clicks, or a crafted amount | Cap at the pending amount of the pair under the ledger lock (`SPLIT_007`) |
| Double charge on retry | Network retry of a settlement | Mandatory idempotency key, replay returns the original result |
| Rewriting history | Editing an old expense after people paid | Corrections are revisions; after a settlement only managers with a reason |
| Look-alike members | `bob` vs `bob ` vs `Bob` vs `bób` | Exact comparison, binary NO PAD collations, no normalisation |
| Float rounding abuse | `0.1 + 0.2` | Integer minor units only, parser refuses extra decimals |
| Overflow | Huge amounts or weights | Hard ceilings (amount < 2^40, weight ≤ 10 000), `BIGINT`, strict digit conversion of database values |
| Race between check and write | Access revoked between lookup and write | Access re-checked inside the unit against locked rows |
| Data leak in logs | Labels or notes in logs | Static messages; events and audit carry ids and amounts only |

## Mitigations

### Access

- Deny by default: without a user, without membership or without a matching rule the answer is no.
  `security.manager_roles` is empty by default (nobody manages through HTTP).
- The guard checks every operation **inside** its write unit after locking the ledger, against fresh rows, then the
  `nowo_split_kit.access_check` event may deny (a deny sticks) or grant.
- The voter exposes the same decisions as `SPLIT_*` attributes on `SplitPermissionSubject` for host controllers and
  templates.
- **User binding (HTTP channel).** A security user acts only as its own actor: the user identifier, or
  `actorFor($user)` when the `actor_resolver` service implements `SplitUserActorResolverInterface` (hosts whose
  identifiers are e-mail addresses and whose refs are their own ids). An operation called for another actor gets the
  `allow_unauthenticated` rule (off: denied); the reserved `system` actor is never bound to a user. The mapping comes
  from your trusted resolver, never from request data; keep `current()` and `actorFor()` in agreement.
- `allow_unauthenticated` exists for demos only (`canForActor()` with the given actor); never enable it in production.
- **Trusted channels.** `SplitContext::host($actor)` and `SplitContext::console($actor)` are trusted: the default
  checker treats host and console code as able to manage ledgers and members, and the actor you pass is taken as is.
  Build them only from identities your own code has already authenticated and authorised (your use case, your
  command's `--actor` typed by an operator). **Never build them from request data** (a route parameter, a header, a
  form field, a JSON body): in a controller use `SplitContext::http()`, whose actor comes from the security user
  through `SplitActorResolverInterface` and whose decisions follow the member rules.

### Money integrity

- Σ shares = total for every revision (constructor invariant), Σ net = 0 per ledger checked before every commit
  (`SPLIT_013`), `verify` recomputes from the facts.
- Settlements are capped at `min(debt of from, credit of to)`; voids and corrections reverse exactly what was applied.
- Corrections keep every revision (author, time, reason); voids keep the fact with its voider and reason.

### Concurrency

One ledger row lock per write unit, fresh reads after it (locking reads inside a host transaction), replay and `ConcurrencyConflict` ([CONCURRENCY.md](CONCURRENCY.md)).

### Exact identifiers

Ledger refs, member refs, actor refs and idempotency keys compare exactly (REQ-SEC-006): no trimming, case folding or
Unicode normalisation in PHP; binary NO PAD collations (`utf8mb4_0900_bin`, MariaDB `utf8mb4_nopad_bin`) on MySQL /
MariaDB; text in PostgreSQL and `BINARY` in SQLite. Refs are 1..128 bytes of valid UTF-8 without control or format
characters (ZWSP, bidi controls, soft hyphen) and without leading or trailing whitespace (NBSP included); keys are
1..255 printable ASCII. Tests cover case, padding, NBSP, ZWSP, bidi controls, invalid UTF-8 and NFC / NFD
look-alikes (`bób` precomposed and decomposed are two members).

### Input validation

Amounts are `int` (1..`max_amount_minor`), weights 0..10 000, participants ≤ `max_participants`, labels ≤ 200 /
120 characters, dates `Y-m-d`, currency `[A-Z]{3}`, exponent 0..3. Every failure is a `SplitKitException` with a
static message.

## Secrets and cryptography

The bundle stores no secret. SHA-256 is used for integrity only: the request hash of an idempotency record (canonical
JSON of the request, compared with `hash_equals`). Ids are UUID v7 (ordering, not secrecy).

## Logging

Exception messages and log records are static (translation keys `split_kit.error.*`) with structured context:
operation, ledger ref, ids, counts, error code. Never a label, note, reason or amount string typed by a user. Events
and audit records carry value objects and ids only (`SplitAuditRecord`: operation, ledger, subject id, revision,
amount, actor, channel).

## Permissions and exposure

- 0.1 exposes no route, controller or public HTTP API.
- Defaults: members see and add; creator or payer corrects and voids; parties settle; managers nobody; console granted
  but deniable by a listener; no unauthenticated access outside demos.
- The demo binds to 127.0.0.1 and uses demo-only credentials documented in its README.

## Limits, DoS and timeouts

No outbound HTTP, no subprocess (REQ-RUNTIME-001). Bounds: participants per expense (200), members per ledger (500),
amount ceiling, the exact transfer planner limited to 16 members (≈ 1 M steps), keyset pages of 50, chunked purge and
erasure, the database lock-wait timeout with at most `transaction.max_replays` attempts.

## CSRF and admin UI

0.1 has no form or page. Host forms that call the bundle must carry a CSRF token (the demo uses FormKit forms with
CSRF). The 0.2 pages and the session-authenticated API will enforce CSRF on every POST (REQ-SEC-005).

## Dependency and updates

`composer audit` runs in every CI matrix cell (Critical / High fail the build) and before each tag. Runtime
dependencies are Symfony components, Doctrine DBAL / ORM / bundle, `nowo-tech/transaction-contract` and
`nowo-tech/transaction-doctrine`; Dependabot proposes updates weekly. Security fixes are released as patch versions of
the supported minor ([`.github/SECURITY.md`](../.github/SECURITY.md)).

## Residual risks

- **Host checker**: a custom `SplitKitAccessCheckerInterface` decides everything; run the contract test kit on it.
- **Host voter**: a host voter that grants `SPLIT_*` overrides the bundle's deny-by-default (Symfony `affirmative`).
- **Host context**: code that calls the bundle with `SplitContext::host()` is trusted to manage ledgers and members;
  never build a host context from request data.
- **Console**: granted by default; restrict it with a `nowo_split_kit.access_check` listener when shell users are not
  all trusted operators.
- **Free text** written by a member (labels, notes) stays after erasure (shared record); `redactText()` blanks it.
- **Idempotency records** are kept for the ledger's life by default (Q-SPL-7); they hold the actor ref and a hash, no
  request content.

## Release security checklist (12.4.1)

Confirm before each 0.x tag and 1.0.0 in the release PR or tag note:

| # | Item | How |
| --- | --- | --- |
| 1 | SECURITY.md current | This file and [`.github/SECURITY.md`](../.github/SECURITY.md) (supported versions) |
| 2 | `.env` ignored | `.gitignore` covers `.env`; the demo ships `.env.example` only |
| 3 | No secrets in the repository | No credential in code, tests, fixtures, demos or docs |
| 4 | Safe configuration and recipe | Deny by default, no managers, no unauthenticated access |
| 5 | Input / output | Integer amounts, exact refs, length checks; static messages |
| 6 | Dependencies | `composer audit` clean (CI and before the tag) |
| 7 | No secrets in logs | Static messages, ids only in logs, events and audit |
| 8 | Cryptography | SHA-256 for integrity only |
| 9 | Permissions and exposure | Access matrix tests green; no HTTP surface in 0.1 |
| 10 | Limits / DoS | Limits and planner bound unchanged or documented |
| 11 | AI security audit (REQ-SEC-004) | Immediate audit of the slice (money, permissions, concurrency) recorded with a passing grade, every blocking finding fixed |

## Reporting

Report vulnerabilities privately by e-mail to **hectorfranco@nowo.tech** or through GitHub Security Advisories of
`nowo-tech/SplitKitBundle`. Please do not open a public issue. See [`.github/SECURITY.md`](../.github/SECURITY.md).
