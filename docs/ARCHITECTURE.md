# Architecture

## Table of contents

- [Layers](#layers)
- [Ports](#ports)
- [Layer rules](#layer-rules)
- [Architecture checks](#architecture-checks)
- [Flow of a write](#flow-of-a-write)
- [Persistence](#persistence)
- [Host kinds](#host-kinds)

## Layers

| Layer | Namespace | Content |
| --- | --- | --- |
| Domain | `Domain\` | Value objects (`LedgerRef`, `MemberRef`, `ActorRef`, ids, `CurrencyCode`, `MinorUnits`, `IdempotencyKey`, enums), ledger snapshots (`Ledger`, `Member`, `Expense`, `ExpenseRevision`, `ShareLine`, `Settlement`, `BalanceFacts`), `Splitter`, `BalanceSheet`, `TransferPlanner`, money parser / formatter, ports, events, exceptions, `SplitKitSettings`, `SplitAuditRecord`. Plain PHP + PSR |
| Application | `Application\` | `SplitOperations`, `SplitQueries`, `LedgerMaintenance`, `SplitContext`, input DTOs, views, and the `Internal\` write-unit helpers (`LedgerUnit`, `Access`, `Idempotency`, `UnitWork`, `Views`) |
| Infrastructure | `Infrastructure\` (except `Symfony\`) | `DbalLedgerStore`, `DbalWriteRunner`, `ConnectionOnlyRegistry`, `Row`, `TableNames`, the read-only Doctrine entities and `SchemaMetadataListener`, `PsrLogAuditSink`, `StaticConfigProvider`, `UuidV7IdGenerator` |
| UI | `Infrastructure\Symfony\{Command,Security,Event}` | Console commands; guard, voter, default checker, actor resolver; the access-check event |
| DependencyInjection | `Infrastructure\Symfony\DependencyInjection\`, `NowoSplitKitBundle` | Configuration tree, service definitions, `BridgePass` |
| Bridge | `Bridge\` | AuditKit sink, CurrencyKit exponent provider, Scheduler purge |
| Testing | `Testing\` | `SplitKitAccessCheckerContractTestCase` and the in-memory doubles hosts may reuse |

## Ports

| Port (`Domain\Port`) | Default adapter | A host may replace it with |
| --- | --- | --- |
| `LedgerStoreInterface` | `DbalLedgerStore` | — (internal) |
| `WriteRunnerInterface` | `DbalWriteRunner` (transaction-doctrine) | — (internal) |
| `SplitKitAccessCheckerInterface` | `ConfigurableSplitKitAccessChecker` | `security.access_checker` |
| `SplitAccessGateInterface` | `SplitKitGuard` | — |
| `SplitActorResolverInterface` (optionally `SplitUserActorResolverInterface`: `actorFor($user)`) | `SecurityActorResolver` | `actor_resolver` |
| `SplitKitConfigProviderInterface` | `StaticConfigProvider` | `config_provider` |
| `SplitAuditSinkInterface` | `AuditKitSplitAuditSink` or `PsrLogAuditSink` | `audit.sink` |
| `CurrencyExponentProviderInterface` | `CurrencyKitExponentProvider` when CurrencyKit is installed, else none | a service with the id `nowo_split_kit.exponent_provider` |
| `IdGeneratorInterface` | `UuidV7IdGenerator` | — |

Ports take value objects and `?object $user`; none mentions Doctrine, HTTP, Console or Symfony Security types
(REQ-ARCH-001).

## Layer rules

- Domain depends on nothing but PSR interfaces; no `float` in money code.
- Application depends on Domain (and transaction-contract's exception types); it never sees DBAL, Doctrine or Symfony.
- Infrastructure implements Domain ports; it never calls UI.
- UI (console, security, events) calls Application; DependencyInjection wires everything.
- Bridges are compiled in only when the bridged package's service exists (`BridgePass`).
- Testing is shipped for hosts; nothing in `src/` depends on it.

## Architecture checks

- **Deptrac** (`composer deptrac`, CI): the rules above, fail on violations, uncovered dependencies and unassigned
  classes; `skip_violations` is empty (REQ-ARCH-002).
- **PHPStan** level max with the FrankenPHP rulesets; **Rector**; **PHP-CS-Fixer** (PER-CS); **Igor**.
- `BundleWiringTest` boots a standard host (attribute mapping, default checker) and a DDD host (XML mapping, named
  entity manager, custom checker and resolver); `SchemaTest` checks both mappings give the same schema.

## Flow of a write

```
host controller / use case
  └─ SplitOperations::recordSettlement(ref, input, key, context)
       ├─ Access: context, actor, visible ledger (read)
       └─ WriteRunner::write(unit)                      ← one transaction, replayed on lock conflicts
            ├─ store.lockLedger (FOR UPDATE)
            ├─ store.findIdempotency → replay?
            ├─ store.lockMembers (by id; FOR UPDATE only when nested in a host transaction)
            ├─ Access::authorize (guard → checker → access_check event)
            ├─ BalanceFacts / pending cap / Settlement
            ├─ LedgerUnit::apply(deltas) → finish (Σ = 0, revision + 1)
            └─ store.insertIdempotency
       ├─ events (after commit; inside a host transaction: after its outermost commit, AfterCommitQueue)
       └─ audit sink (after commit; a failure is logged, never undoes the write)
```

## Persistence

Seven bundle-owned tables (`<prefix>split_*`), written only through DBAL by `DbalLedgerStore` inside write units. The
Doctrine entities in `Infrastructure\Doctrine\Entity` are **read-only** mappings (attribute default, XML twin under
`Resources/config/doctrine`) prepended to one entity manager, so the host's schema tool and migrations see the tables
(Q-SPL-8). `SchemaMetadataListener` applies the prefix and the binary collations. The bundle never persists, flushes,
clears or resets an entity manager.

## Host kinds

| | Standard Symfony host | DDD / hexagonal host |
| --- | --- | --- |
| Calls | Controllers call `SplitOperations` | The host's Application layer calls it behind its own port |
| Ids | Entity ids as refs | UUIDs (canonical lowercase) as refs |
| Access | Default checker + `manager_roles` | Own checker over the host's membership model |
| Storage | Default connection, attribute mapping | XML mapping, same or a separate connection |
| Events | Symfony dispatcher | Mapped to the host's outbox / bus |
