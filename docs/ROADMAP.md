# Roadmap

## Table of contents

- [Slices](#slices)
- [0.2.0: UiKit pages and JSON API](#020-uikit-pages-and-json-api)
- [0.3.0](#030)
- [0.4.0 and later](#040-and-later)
- [Candidates from the demo](#candidates-from-the-demo)
- [Road to 1.0.0](#road-to-100)

The bundle is built slice by slice from [CONTRACT.md](CONTRACT.md) (section 20). Each slice is one or more pull
requests with tests, docs and a green CI; every 0.x tag waits for its immediate security audit (money, permissions,
concurrency).

## Slices

| Slice | Version | Content | Status |
| --- | --- | --- | --- |
| S0 scaffold | `main`, no tag | Composer, Docker (MySQL 8.4 + 9.7, MariaDB 11.4, PostgreSQL 17), Makefile + `release-check`, CI, PHPStan, Igor, Rector, CS, Deptrac, coverage gate, Spec Kit baseline, docs set, Flex recipe, strict config tree | Done (with 0.1.0) |
| A: core | **0.1.0** | Splitter, balances, transfer planner, parser, operations, locking, idempotency, storage + mapping, access port + voter + event, audit + AuditKit / CurrencyKit bridges, erasure / purge / verify, console, contract test kit, demo, 10 locales | Built on `feat/0.1.0`, waiting for the immediate audit |
| B: UI + API | 0.2.0 | Below | Not started |
| C | 0.3.0 | Below | Not started |
| Later | 0.4+ | Below | Not started |

## 0.2.0: UiKit pages and JSON API

- Pages mounted by the host under its own path with `{ledgerRef}` (route names `nowo_split_kit_*`), UiKit +
  FormKit, phone first: ledger page (balances, suggested transfers with *Record payment*, expenses, settlements),
  expense form with a server-rendered per-participant preview, revision timeline with *Void*, settlement dialog
  prefilled from a suggestion with a hidden idempotency key, void confirm. CSRF on every POST, branded 409 page.
- JSON API `<prefix>/split/v1/ledgers/{ledgerRef}/…` with OpenAPI 3.1: balances with `ETag`, expenses (`If-Match`
  required on change), settlements (`Idempotency-Key` required), RFC 9457 problem answers with `SPLIT_0xx`,
  `CONFLICT_00x`, `ACCESS_00x`; `transaction.conflict_status` (409 / 503).
- Twig filter `split_money`; Playwright e2e of the pages (100,01 EUR among three ⇒ 33,34 / 33,34 / 33,33, partial
  payment, correction, void, phone width) and screenshots.

## 0.3.0

- Import operation for existing ledgers (open-fairshare migration): historical expenses written as exact splits so
  balances stay identical to the cent, then `verify`.
- Expense categories (`category` key), a `redactText` UI, CSV export of a ledger.

## 0.4.0 and later

- Multi-currency ledgers (per-expense currency with a fixed rate), recurring expenses, itemised receipts, CurrencyKit
  display totals.

## Candidates from the demo

Found while building `demo/symfony8`; to decide with 0.2.0 (the pages need them too):

- A public error-message helper (translation key + `%parameter%` placeholders) so hosts do not rebuild it from
  `SplitKitException::parameters()`.
- Money-formatted parameters (`pendingMinor`, `maxMinor`, `netMinor`) in messages, with the ledger's exponent.
- Look up an expense by its `externalRef` (idempotent host imports without an idempotency key).

## Road to 1.0.0

After Quedamos (spec 003, expense ledger) and the open-fairshare migration run on it: `bundle-req-audit` 100 %,
REQ-SEC-004 audit, public API frozen.
