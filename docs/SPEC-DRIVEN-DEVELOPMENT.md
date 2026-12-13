# Spec-driven development

This document is the single entry point for **what SplitKitBundle guarantees**, **how it is proven** and **which
`REQ-*` anchors** the Makefile and CI carry. There is no separate executable spec language: **PHPUnit**, **PHPStan**
and **Deptrac** are the normative proof alongside the prose.

## Table of contents

- [Layers kept in sync](#layers-kept-in-sync)
- [User stories](#user-stories)
- [Bundle functional scope](#bundle-functional-scope)
- [Validating the functional spec](#validating-the-functional-spec)
- [Requirement identifiers](#requirement-identifiers)
- [Contributor workflow](#contributor-workflow)
- [Relationship to Engram](#relationship-to-engram)
- [GitHub Spec Kit](#github-spec-kit)
- [See also](#see-also)

## Layers kept in sync

| Layer | Role | Where |
| --- | --- | --- |
| Design contract | Domain model, money and rounding, split algorithm, balances and transfers, write semantics, locking, idempotency, storage, access, privacy, configuration, worker design, tests, slices; answers and 0.1.0 deviations | [CONTRACT.md](CONTRACT.md) |
| GitHub Spec Kit baseline | Feature spec (user scenarios, `FR-*`, `SC-*`, non-goals) and the 100 % code inventory of `src/` | [`specs/001-baseline/spec.md`](../specs/001-baseline/spec.md), [`specs/001-baseline/code-inventory.md`](../specs/001-baseline/code-inventory.md), manual in [SPEC-KIT.md](SPEC-KIT.md) |
| Product behaviour | What integrating applications may rely on | [USAGE.md](USAGE.md), [CONFIGURATION.md](CONFIGURATION.md), [INSTALLATION.md](INSTALLATION.md), [ALGORITHMS.md](ALGORITHMS.md), [CONCURRENCY.md](CONCURRENCY.md), [SECURITY.md](SECURITY.md), [PRIVACY.md](PRIVACY.md) |
| Traceability anchors | Stable `REQ-*` ids in the Makefile and CI, so PRs and issues can cite tooling behaviour | [Requirement identifiers](#requirement-identifiers) |
| Change management | Consumer-facing deltas | [CHANGELOG.md](CHANGELOG.md), [UPGRADING.md](UPGRADING.md), [RELEASE.md](RELEASE.md) |

Every change that adds, moves or removes a source file updates the baseline spec, the code inventory and the integrator
docs in the same pull request.

## User stories

| ID | Story | Scope | Integrator docs |
| --- | --- | --- | --- |
| US-01 | **As an** integrator, **I want** to keep a group's shared expenses in integer minor units with equal, exact, percentage and shares splits **so that** every cent is accounted for and the same input always gives the same parts. | Splitter, parser, expenses | [ALGORITHMS.md](ALGORITHMS.md), [USAGE.md](USAGE.md#expenses) |
| US-02 | **As a** member, **I want** to see who owes whom and the fewest payments that settle the group **so that** settling up is simple. | Balances, transfer planner | [USAGE.md](USAGE.md#queries), [ALGORITHMS.md](ALGORITHMS.md#suggested-transfers) |
| US-03 | **As a** member, **I want** to record a payment that can never exceed what is pending and is recorded once even if I retry **so that** balances never flip or double. | Settlements, cap, idempotency | [USAGE.md](USAGE.md#settlements), [CONCURRENCY.md](CONCURRENCY.md) |
| US-04 | **As a** member, **I want** corrections and voids kept as revisions, with settled expenses protected **so that** nobody silently rewrites what others already paid against. | Revisions, voids, `SPLIT_EXPENSE_CORRECT_SETTLED` | [USAGE.md](USAGE.md#expenses) |
| US-05 | **As a** security owner, **I want** deny-by-default access per action, checked against locked data, with an event and a custom checker **so that** only members see a ledger and only parties settle. | Guard, voter, checker, event, contract test kit | [SECURITY.md](SECURITY.md), [USAGE.md](USAGE.md#access-mapping) |
| US-06 | **As a** platform maintainer, **I want** worker-mode safety and correct writes under contention on MySQL, MariaDB and PostgreSQL **so that** the bundle runs on a kept-alive kernel next to live traffic. | Stateless services, ledger lock, write units | [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md), [CONCURRENCY.md](CONCURRENCY.md) |
| US-07 | **As a** data protection officer, **I want** erasure by pseudonym, a member export and a ledger purge **so that** the host answers GDPR requests without breaking the other members' balances. | Erasure, export, purge, redaction | [PRIVACY.md](PRIVACY.md) |

## Bundle functional scope

**Goal:** a reusable group expense ledger for Symfony: exact integer money, deterministic splits and transfers,
capped idempotent settlements and safe concurrent writes, over opaque host ids, for standard and DDD hosts.

**In scope (0.1.0):** domain (value objects, splitter, balances, transfer planner, parser / formatter), application
services, DBAL store and write units, read-only mapping, access guard / voter / checker / event, audit with AuditKit
bridge, CurrencyKit and Scheduler bridges, erasure / export / purge / verify, console commands, contract test kit,
translations, demo ([CONTRACT.md](CONTRACT.md) slice A).

**Explicit non-goals:** payments or money movement, multi-currency ledgers (0.4+), receipts and categories (0.3+),
UiKit pages and a JSON API in 0.1 (0.2.0), host-owned entities extending bundle classes.

**Not in the Packagist API:** `tests/`, `demo/`, `specs/`, `.specify/`, `.cursor/` (excluded from the archive) and the
`@internal` classes (`ExactText`). The demo is illustrative only.

## Validating the functional spec

```bash
make test-coverage-100   # PHPUnit (Unit, Integration, Database on SQLite) + 100 % of src/
make test-with-db        # Database suite on MySQL 8.4 + 9.7, MariaDB 11.4 and PostgreSQL 17 (REQ-TEST-005)
make phpstan igor        # PHPStan level max + FrankenPHP worker rulesets, Igor worker-state audit
composer deptrac         # layer rules (REQ-ARCH-002)
composer qa              # cs-check + test
make qa                  # the same in the container
make release-check       # the whole pre-release chain
```

Coverage floor: **100 %** of `src/`. Any behaviour change ships with tests under `tests/`.

## Requirement identifiers

| `REQ-*` | Where | Meaning |
| --- | --- | --- |
| REQ-MAKE-001 / 002 | `Makefile` (`help`, `ensure-up`, `release-check`) | Standard targets, sequential release chain |
| REQ-MAKE-007 | `Makefile` `down-dev` | Stop without removing volumes |
| REQ-MAKE-008 | `Makefile` `update-deps` | Bundle then demo dependency updates (optional monorepo include) |
| REQ-MAKE-010 | `Makefile` `COMPOSE_BIN` | Docker Compose V2 first |
| REQ-MAKE-004 / REQ-I18N-002 | `Makefile` `validate-translations` | YAML syntax and key parity of the locales |
| REQ-TEST-003 / 006 | `Makefile` `test-coverage-100`, `coverage-check` | 100 % gate |
| REQ-TEST-005 | `Makefile` `test-with-db`, `test-coverage-with-db` | Database suite on a server |
| REQ-TEST-011 | `Makefile` `demo-smoke`; CI "Demo smoke" | Demo boots, HTTP 200 |
| REQ-DEMO-013 | `Makefile` `test-e2e`, `demo-screenshots`; `e2e.yml` | Playwright e2e and README screenshots |
| REQ-CS-001 | `Makefile` `validate-phpdoc` | PHPDoc on every class and public method |
| REQ-CS-008 | `Makefile` `igor` | Igor worker-state audit |
| REQ-ARCH-002 | `deptrac.yaml`, `composer deptrac` | Layer dependencies |
| REQ-TWIG-004 / 005 | `Makefile` `check-twig-extra`, `check-no-raw-html-form` | Twig Extra in Twig demos; no raw form tags |
| REQ-REL-003 | `Makefile` `check-open-prs` | No open PRs left at release |
| REQ-GIT-001 | `Makefile` `setup-hooks`, `check-no-cursor-coauthor`, `strip-cursor-coauthor-from-history`; CI job "Git history" | No agent co-author trailers |
| REQ-RUNTIME-003 | CI job "Databases" | Real-database concurrency suite |

When scripted behaviour changes, update the matching anchor comment and this table in the same pull request.

## Contributor workflow

1. **Clarify** the behaviour against [CONTRACT.md](CONTRACT.md) and the baseline spec (add or adjust `US-*`, `FR-*`,
   `SC-*` first).
2. **Implement with tests**: a failing test first where practical; keep the 100 % gate, PHPStan, Deptrac, Igor and
   the worker test green.
3. **Anchor scripts**: tooling changes keep or add their `REQ-*` comment.
4. **Ship integrator docs**: USAGE / CONFIGURATION / ALGORITHMS / CONCURRENCY / SECURITY / PRIVACY / CHANGELOG / UPGRADING whenever behaviour or
   configuration changes; refresh `specs/001-baseline/code-inventory.md` when `src/` files change.

## Relationship to Engram

[ENGRAM.md](ENGRAM.md) covers the organisation-wide plane (Engram MCP memory, `.cursor/mcp.json`, checklist hygiene).
This document covers the product plane (behaviour and traceability). Neither replaces the other; Engram points here
for local `REQ-*` traceability.

## GitHub Spec Kit

The repository is initialised for GitHub Spec Kit (`specify init --here --force --integration cursor-agent --script
sh`; `.specify/`, Cursor Agent skills in `.cursor/skills/speckit-*`). The full manual (install, initialise, navigate
`.specify/` vs `specs/`, skills) is [SPEC-KIT.md](SPEC-KIT.md). The baseline lives in
[`specs/001-baseline/`](../specs/001-baseline/): `spec.md` (scenarios, requirements, success criteria) and
`code-inventory.md` (every file of `src/` mapped to `FR-*`). Keep the inventory aligned with `src/` in every pull
request that adds, moves or removes a source file.

## See also

- [GitHub Spec Kit](SPEC-KIT.md) · [Baseline spec](../specs/001-baseline/spec.md)
- [Usage](USAGE.md) · [Configuration](CONFIGURATION.md) · [Installation](INSTALLATION.md)
- [Contributing](CONTRIBUTING.md) · [Release](RELEASE.md)
- [Demo with FrankenPHP](DEMO-FRANKENPHP.md) · [FrankenPHP worker audit](FRANKENPHP-WORKER-AUDIT.md)
