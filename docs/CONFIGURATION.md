# Configuration

Every key is optional; the tree is strict (an unknown key fails the container build, REQ-SF-006). File:
`config/packages/nowo_split_kit.yaml`.

## Table of contents

- [Full reference](#full-reference)
- [Settings table](#settings-table)
- [Runtime settings provider](#runtime-settings-provider)
- [Standard and DDD hosts](#standard-and-ddd-hosts)
- [Messenger: purge message](#messenger-purge-message)
- [Translation overrides](#translation-overrides)

## Full reference

```yaml
nowo_split_kit:
    doctrine:
        connection: default            # DBAL connection of the bundle tables (env-only)
        entity_manager: null           # entity manager that gets the read-only mapping; null = the default one
        table_prefix: nowo_            # [a-z0-9_]{0,32}
        mapping: attribute             # attribute (standard host) | xml (DDD host)
    transaction:
        max_replays: 3                 # 0..10 replays after a deadlock / lock wait timeout / serialization failure
    limits:
        max_amount_minor: 99999999999  # 1..999999999999, per expense and per settlement
        max_participants: 200          # 1..1000, per expense
        max_members_per_ledger: 500    # 2..10000
    transfers:
        exact_max_members: 12          # 0..16 non-zero balances solved exactly; 0 = greedy only (Q-SPL-2)
    settlement:
        cap: pending_pair              # min(debt of the payer, credit of the receiver) (Q-SPL-3)
        void_window: PT24H             # ISO 8601 duration; the recorder may void within it, managers always
    members:
        leave_requires_zero: true      # a member leaves only with a zero balance
    idempotency:
        required_for: [record_settlement]   # operations that refuse a call without a key (SPLIT_017)
        ttl: null                      # null = kept for the ledger's life (Q-SPL-7); or an ISO 8601 duration >= P30D
    audit:
        auditkit: true                 # use AuditKit's action log when the bundle is installed
        sink: null                     # service id of a SplitAuditSinkInterface; null = AuditKit or the log
        require_reason_after_settlement: true   # corrections / voids of a settled expense need a reason
    security:
        manager_roles: []              # roles of ledger managers (default: nobody)
        access_checker: null           # service id of a SplitKitAccessCheckerInterface
        allow_unauthenticated: false   # demos only: HTTP calls without a security user use canForActor()
    actor_resolver: null               # service id of a SplitActorResolverInterface (SplitUserActorResolverInterface maps users)
    config_provider: null              # service id of a SplitKitConfigProviderInterface (REQ-RUNTIME-004)
    scheduler:
        enabled: false                 # schedule "nowo_split_kit": purge idempotency records older than ttl
        frequency: '1 day'
    ui:  { enabled: false }            # 0.2.0; must stay false in 0.1
    api: { enabled: false, prefix: /api }   # 0.2.0; must stay false in 0.1
```

## Settings table

| Key | Default | Source | Notes |
| --- | --- | --- | --- |
| `doctrine.connection` | `default` | env-only / compile time | The connection the write units lock and write |
| `doctrine.entity_manager` | `null` | compile time | Gets the mapping (schema tool, migrations) |
| `doctrine.table_prefix` | `nowo_` | compile time | Change before the first migration |
| `doctrine.mapping` | `attribute` | compile time | `xml` for hosts that keep attributes out of their mapping |
| `transaction.max_replays` | `3` | compile time | After the last attempt: `ConcurrencyConflict` (`CONFLICT_001`) |
| `limits.*` | see above | **runtime** (provider) | Clamped to the bounds above |
| `transfers.exact_max_members` | `12` | **runtime** | 16 is the hard maximum (2^16 subset DP) |
| `settlement.void_window` | `PT24H` | **runtime** | |
| `members.leave_requires_zero` | `true` | **runtime** | `false` lets a member with a balance leave (it stays a party) |
| `idempotency.required_for` | `[record_settlement]` | **runtime** | Values: `create_expense`, `correct_expense`, `void_expense`, `record_settlement`, `void_settlement` |
| `idempotency.ttl` | `null` | **runtime** | Shorter than 30 days is refused |
| `audit.require_reason_after_settlement` | `true` | **runtime** | |
| `audit.auditkit`, `audit.sink` | see above | compile time | |
| `security.*` | see above | env-only / compile time | Deny by default |
| `actor_resolver`, `config_provider` | `null` | compile time | Service ids |
| `scheduler.*` | off | compile time | Needs `symfony/scheduler` + `symfony/messenger` |

## Runtime settings provider

Every key marked **runtime** (the `SplitKitSettings` value object) is read **per operation** from `SplitKitConfigProviderInterface::settings()` (default: `StaticConfigProvider` with the values above). A host that
keeps settings in its database (for instance through InstanceSettings) implements the interface and sets
`config_provider`. The bundle clamps every value in the `SplitKitSettings` constructor (amount ≤ 999 999 999 999,
`exact_max_members` ≤ 16, `ttl` ≥ 30 days, ...), so a provider cannot widen the hard bounds. No value is memoised between requests (worker mode).

## Standard and DDD hosts

| | Standard Symfony host | DDD / hexagonal host |
| --- | --- | --- |
| `doctrine.mapping` | `attribute` | `xml` |
| `doctrine.connection` | `default` | same or a separate connection |
| `security.access_checker` | default checker + `manager_roles` | own adapter over your membership model |
| `actor_resolver` | default (security user identifier) | own `SplitUserActorResolverInterface` (account UUID; e-mail identifiers) |
| Events | Symfony dispatcher | mapped to your outbox / bus by a listener |

See [USAGE.md](USAGE.md) for both paths.

## Messenger: purge message

With `scheduler.enabled: true` the `nowo_split_kit` schedule dispatches `PurgeSplitIdempotency` (no payload) every
`scheduler.frequency`; `PurgeSplitIdempotencyHandler` (`#[AsMessageHandler]`) deletes the idempotency records older than
`idempotency.ttl`.

- **Transport**: the message is routed by your `framework.messenger.routing`. Without a route it is handled
  synchronously inside the scheduler worker (`messenger:consume scheduler_nowo_split_kit`); route it to an async
  transport to run it elsewhere.
- **Retries**: the handler is idempotent (a second run only deletes records that are still expired), so redelivery is
  safe. Use the transport's `retry_strategy` (Symfony default: 3 attempts, exponential back-off).
- **Failure transport**: set `framework.messenger.failure_transport` so a purge that exhausts its retries is kept for
  `messenger:failed:retry`. The handler logs on the `split_kit` channel with the number of deleted records only (no
  ids, no payload).

## Translation overrides

The catalogues live in the domain `NowoSplitKitBundle` (10 locales). The application has priority: create
`translations/NowoSplitKitBundle.<locale>.yaml` (or `.xlf`) in the host, repeat only the keys you change, and Symfony
falls back to the bundle value for every other key. Example, `translations/NowoSplitKitBundle.es.yaml`:

```yaml
split_kit:
  error:
    ledger_not_found: "Este libro no existe."
```

Run `bin/console cache:clear` after adding a file so the catalogue is rebuilt.
