# Upgrading

## Table of contents

- [To 0.1.1](#to-011)
- [To 0.1.0](#to-010)
  - [First release](#first-release)
  - [Tables](#tables)
  - [Configuration](#configuration)
  - [Breaking changes](#breaking-changes)
- [Planned: to 0.2.0](#planned-to-020)

## To 0.1.1

No breaking change and no schema change.

- **Host transactions with savepoints**: if you rolled back your own nested part and worked around the phantom events
  (for example by never wrapping bundle calls in savepoints), you can drop the workaround: events and audit of units
  inside a savepoint you roll back are now dropped. Send raw savepoint statements with `executeStatement()` (or use
  DBAL's nesting) so the middleware sees them ([CONCURRENCY.md](CONCURRENCY.md#host-options)).
- **dama/doctrine-test-bundle (or similar)**: no change needed with a PDO driver; remove any workaround for MySQL error
  1568. Listeners now run for writes the test later rolls back. With mysqli, a transaction opened behind DBAL's back
  makes the write fail with a `LogicException` (before: error 1568).
- **E-mail identifiers**: implement `SplitUserActorResolverInterface` on your `actor_resolver` service to use the HTTP
  channel (`SplitContext::http()`, the `SPLIT_*` voter) instead of `SplitContext::host()`
  ([USAGE.md](USAGE.md#contexts-who-is-calling)). A resolver that only implements `SplitActorResolverInterface` keeps
  the 0.1.0 behaviour (the identifier is the actor).
- **Contract test kit**: a new baseline test checks that a member may view the ledger with the kit's refs. If your
  checker only accepts refs of another shape (UUIDs), override `ledgerRef()` and `memberRef()`
  ([USAGE.md](USAGE.md#contract-test-kit)); `createPlainUser()` receives the member's actor ref.
- **Own `LedgerStoreInterface`** (internal, not a supported extension point): add `findSettlement()` and
  `latestRecordedSettlementRevision()`.
- **Error parameters**: `EXACT_SUM_MISMATCH` `sumMinor` is now the sum of the parts; update a message that relied on it
  being the offending part.
- **Flex**: the recipe is not published yet; see [RECIPE.md](RECIPE.md#without-the-published-recipe).

## To 0.1.0

### First release

0.1.0 is the first release of `nowo-tech/split-kit-bundle`: there is nothing to upgrade from. Follow
[INSTALLATION.md](INSTALLATION.md).

### Tables

Create the seven `<prefix>split_*` tables (default prefix `nowo_`) with your migrations or the Doctrine schema tool
([INSTALLATION.md](INSTALLATION.md#create-the-tables)). The bundle ships no migrations.

### Configuration

Everything is optional; the defaults are deny-by-default (no managers). Set `security.manager_roles` or your own
`security.access_checker`, and `doctrine.mapping: xml` in a DDD host ([CONFIGURATION.md](CONFIGURATION.md)).
`ui.enabled` and `api.enabled` must stay `false` in 0.1.

### Breaking changes

None (first release).

## Planned: to 0.2.0

0.2.0 adds UiKit pages and a JSON API behind `ui.enabled` / `api.enabled` (both opt-in). No table change is planned;
if one becomes necessary it will be listed here with its migration.
