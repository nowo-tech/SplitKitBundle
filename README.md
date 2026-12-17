# Split Kit Bundle

[![CI](https://github.com/nowo-tech/SplitKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/SplitKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/split-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/split-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/split-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/split-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%20%7C%208.2-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/SplitKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/SplitKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** Install it from [Packagist](https://packagist.org/packages/nowo-tech/split-kit-bundle) and give it a star on [GitHub](https://github.com/nowo-tech/SplitKitBundle).

**Group expense ledger for Symfony.** Members of a ledger (a trip, a dinner, a shared flat) record who paid what for
whom; the bundle keeps exact balances in integer minor units, suggests the minimum transfers that settle everyone, and
records capped, idempotent settlements. Every amount is an integer number of minor units: no float anywhere.

**Standard Symfony by default, DDD / hexagonal opt-in:** a standard host calls `SplitOperations` from its controllers
with entity ids as refs; a DDD host calls it behind its own port with UUIDs as refs, an own access checker and the XML
mapping. The public API is interfaces and value objects with no Symfony, Doctrine or HTTP types; the bundle's tables
are mapped read-only and written through DBAL, so the bundle never flushes, clears or resets an entity manager.

> 📋 **Compatible with Symfony 7.4, 8.0, 8.1 and 8.2** · PHP 8.2+ (Symfony 8.x requires PHP 8.4+)

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly** (kernel kept between requests, no reset: see
[docs/FRANKENPHP-WORKER-AUDIT.md](docs/FRANKENPHP-WORKER-AUDIT.md)).

![Split Kit demo: a 100,01 EUR expense split 33,34 / 33,34 / 33,33, balances and suggested transfers](docs/images/demo/ledger-light.webp)

## Features

- **Splits** in four modes: `equal`, `exact` (amounts in minor units), `percentage` (basis points, Σ = 10 000) and
  `shares` (integer weights). Largest-remainder rounding, ties broken by member id byte order: Σ parts = total, always,
  and the same input gives the same bytes ([docs/ALGORITHMS.md](docs/ALGORITHMS.md)).
- **Balances** materialised per member (`net_minor`, Σ = 0 checked on every write), with a `verify` command that
  recomputes them from the facts and repairs drift (audited).
- **Suggested transfers**: the exact minimum number of payments up to 12 non-zero balances (configurable, max 16), a
  deterministic greedy plan above that, with a `minimal` flag and an algorithm id (`sk-min-1` / `sk-greedy-1`).
- **Settlements** capped at what is pending between the two members (min(debt, credit)), recorded by the payer or the
  receiver, with a mandatory idempotency key; voidable by the recorder within a window (default 24 h) or by a manager.
- **Expenses** with corrections as auditable revisions (`expectedRevision` optimistic check) and voids; correcting an
  expense after a settlement needs `SPLIT_EXPENSE_CORRECT_SETTLED` (managers) and a reason.
- **Concurrency**: one ledger row lock (`SELECT … FOR UPDATE`) per write unit, fresh reads after it (READ COMMITTED
  on MySQL / MariaDB; locking reads inside a host transaction under REPEATABLE READ), writers of different ledgers
  never wait for each other, replay after a deadlock and a `ConcurrencyConflict` after the last attempt
  ([docs/CONCURRENCY.md](docs/CONCURRENCY.md)).
- **Idempotency** per (ledger, actor, operation, key) with a request hash: a replay returns the original result, a
  reused key with a different request is refused (`SPLIT_008`). Rows are kept for the ledger's life by default.
- **Access**: `SPLIT_*` voter attributes, a deny-by-default checker (members see and add; creator or payer corrects;
  parties settle; `security.manager_roles` manage), a `nowo_split_kit.access_check` event where a deny sticks, and an
  own checker for DDD hosts. A contract test kit checks custom checkers.
- **GDPR**: erasure pseudonymises the member (balances stay correct for the others), export of a member's data, purge
  of a ledger ([docs/PRIVACY.md](docs/PRIVACY.md)).
- **Audit** through AuditKit when installed (bridge), otherwise the `split_kit` log channel; events after commit with
  ids only. CurrencyKit bridge for currency exponents.
- **Console**: `nowo:split-kit:{ledger:show,verify,member:erase,ledger:purge,idempotency:purge}`.
- **Storage**: seven bundle-owned tables (`nowo_split_*`), binary NO PAD collations for refs on MySQL / MariaDB,
  MySQL 8.4 / 9.x, MariaDB 11.4, PostgreSQL 17 and SQLite.
- 10 locales (en, es, it, fr, pt, de, nl, ca, eu, gl), translation domain `NowoSplitKitBundle`.

UiKit pages and a JSON API arrive in 0.2.0; see [docs/ROADMAP.md](docs/ROADMAP.md).

## Installation

```bash
composer require nowo-tech/split-kit-bundle
```

The recipe registers the bundle and writes `config/packages/nowo_split_kit.yaml`; until it is published on
`symfony/recipes-contrib`, Flex only registers the bundle and you copy the file yourself ([docs/RECIPE.md](docs/RECIPE.md)).
Create the bundle tables with your migrations or the Doctrine schema tool ([docs/INSTALLATION.md](docs/INSTALLATION.md)).

## Quick start

```php
use Nowo\SplitKitBundle\Application\Input\ExpenseInput;
use Nowo\SplitKitBundle\Application\Input\ParticipantInput;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Domain\Model\{ActorRef, CurrencyCode, IdempotencyKey, LedgerRef, MemberRef, MinorUnits, SplitMode};

$trip = new LedgerRef('trip-42');
$ops->ensureLedger($trip, new CurrencyCode('EUR'), new MinorUnits(2), SplitContext::host(new ActorRef('app')));
foreach (['alice', 'bob', 'carol'] as $id) {
    $ops->ensureMember($trip, new MemberRef($id), null, SplitContext::host(new ActorRef('app')));
}

// 100,01 EUR paid by alice, split equally: 3 334 / 3 334 / 3 333 minor units.
$ops->createExpense($trip, new ExpenseInput(new MemberRef('alice'), 10001, SplitMode::Equal, [
    new ParticipantInput(new MemberRef('alice')),
    new ParticipantInput(new MemberRef('bob')),
    new ParticipantInput(new MemberRef('carol')),
]), null, SplitContext::http(new ActorRef('alice')));

$balances = $queries->balances($trip, SplitContext::http(new ActorRef('bob')));   // nets + suggested transfers

$ops->recordSettlement($trip, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 3334),
    new IdempotencyKey($keyFromTheForm), SplitContext::http(new ActorRef('bob')));
```

```bash
bin/console nowo:split-kit:ledger:show trip-42 --format=json
bin/console nowo:split-kit:verify trip-42
```

## Usage paths

**[Standard Symfony host](docs/USAGE.md#standard-symfony-host)**: attribute mapping on the default connection, the
default checker with `security.manager_roles`, the security user's identifier as actor; controllers call
`SplitOperations` and `SplitQueries`.

**[DDD / hexagonal host](docs/USAGE.md#ddd--hexagonal-host)**: XML mapping, same or a separate connection, an own
`SplitKitAccessCheckerInterface` over your membership model and an own `SplitActorResolverInterface`; your Application
layer calls the bundle behind your own port and maps the events to your outbox.

## Demo

`demo/symfony8` (Symfony 8.2, FrankenPHP worker, MySQL 8.4, UiKit + FormKit): the ledger `weekend-trip` with alice,
bob and carol, balances, suggested transfers, forms to add an expense and record a settlement, a non-member denied.
`make -C demo up-symfony8`, then `make test-e2e` and `make demo-screenshots`. See
[docs/DEMO-FRANKENPHP.md](docs/DEMO-FRANKENPHP.md).

| Ledger | Refused settlement | Phone |
| --- | --- | --- |
| ![Ledger](docs/images/demo/ledger-light.webp) | ![Settlement above the pending amount](docs/images/demo/settlement-refused-light.webp) | ![Phone width](docs/images/demo/ledger-phone.webp) |
| ![Ledger, dark](docs/images/demo/ledger-dark.webp) | ![Settlement recorded](docs/images/demo/settlement-recorded-light.webp) | ![Not a member](docs/images/demo/not-a-member.webp) |

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)
- [Roadmap](docs/ROADMAP.md)

### Additional documentation

- [Flex recipe](docs/RECIPE.md)
- [Algorithms (split, rounding, balances, transfers)](docs/ALGORITHMS.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Concurrency](docs/CONCURRENCY.md)
- [FrankenPHP worker audit](docs/FRANKENPHP-WORKER-AUDIT.md)
- [Privacy](docs/PRIVACY.md)
- [Contract](docs/CONTRACT.md)
- [Demo with FrankenPHP](docs/DEMO-FRANKENPHP.md)
- [GitHub Actions CI](docs/GITHUB_CI.md)
- [PSR evaluation](docs/PSR.md)

## Tests and coverage

- Unit, integration and database suites (PHPUnit): value objects, the splitter (tables, P-04 vectors and random
  property checks), the transfer planner (optimality against brute force for k ≤ 8, determinism, k = 16 budget), every
  operation on the in-memory store and on DBAL, the console commands, the access matrix, the container wiring of a
  standard and a DDD host, and a worker test (one kernel, 300 requests, two ledgers and two actors, flat memory). The
  database suite runs on SQLite and, in CI, on MySQL 8.4, MySQL 9.7, MariaDB 11.4 and PostgreSQL 17, including the
  two-connection race tests (P-05).
- Coverage:
  - PHP: 100%
  - TS/JS: N/A
  - Python: N/A

## License

MIT. See [LICENSE](LICENSE).

## Author

Created by [Héctor Franco Aceituno](https://github.com/HecFranco) at [Nowo.tech](https://nowo.tech).
