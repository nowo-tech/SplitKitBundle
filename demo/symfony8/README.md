# Split Kit Bundle demo (Symfony 8.2, FrankenPHP worker, MySQL 8.4)

```bash
make up         # http://localhost:8272 (127.0.0.1 only); creates the schema and the demo ledger
make setup      # composer install + database schema
make seed       # app:demo:reset (idempotent): ledger weekend-trip, alice / bob / carol, one expense
make reset      # app:demo:reset --purge: wipe the ledger and create it again (clean state)
make down
```

Sign in at `/login` (demo only, the password of every user is `demo`):

| User | Role | What the bundle lets it do |
|---|---|---|
| `alice`, `bob`, `carol` | member of `weekend-trip` | see the ledger, add expenses, record a settlement they are a party of |
| `dave` | signed in, **not** a member | HTTP 404 (the ledger is hidden from non-members) |
| `admin` | `ROLE_ADMIN` = `nowo_split_kit.security.manager_roles` | sees and manages every ledger without being a member |

## What the demo shows

The ledger `weekend-trip` (EUR, 2 decimals) starts with one expense of **100,01 EUR paid by alice, split equally**
among alice, bob and carol. Largest-remainder rounding gives **33,34 / 33,34 / 33,33** (the first members by ref take
the extra cent), so alice is owed 66,67 and bob and carol owe 33,34 and 33,33. The home page (`/`) has:

- **Balances** per member and the **suggested transfers** (the exact minimum number of payments);
- the **expense** and **settlement** lists;
- a FormKit form to **add an equal expense** (payer, amount as text such as `24,50`, participants), parsed to minor
  units with integer arithmetic only (`MinorAmountParser`);
- a FormKit form to **record a settlement** (from, to, amount, note), prefilled from a suggested transfer, with a hidden
  **idempotency key** generated on every render: posting the same page twice is a replay, not a second payment. A
  settlement above what is pending between the two members is refused (`SPLIT_007`).

Errors of the bundle (`SplitKitException`) are shown as flash messages translated with the bundle's own domain
`NowoSplitKitBundle`. Every POST carries a CSRF token. The bundle's own UI pages and JSON API arrive in 0.2.0, so the
demo has its own controller (`src/Controller/DemoController.php`) and templates.

FrankenPHP **worker mode** is the default (`FRANKENPHP_MODE=worker` in `.env`; `classic` + `docker compose up -d` to
switch). Dev stack: WebProfiler, DebugBundle, Twig Inspector, Hot Reload (dev/test only).

```bash
bin/console nowo:split-kit:ledger:show weekend-trip      # balances and suggested transfers (inside make shell)
bin/console nowo:split-kit:verify                        # recompute the balances from the facts
make test             # lint:container, lint:twig, nowo:split-kit:verify
make verify           # HTTP 200 on /login
make test-e2e         # Playwright (official image), after make up; starts from make reset
make demo-screenshots # refresh ../../docs/images/demo/*.webp
```

## Screenshots

Captured by `make demo-screenshots` (Playwright, converted to WebP).

![Login](../../docs/images/demo/login.webp)

![Ledger: the 100,01 EUR split 33,34 / 33,34 / 33,33, balances and suggested transfers](../../docs/images/demo/ledger-light.webp)

![Ledger, dark](../../docs/images/demo/ledger-dark.webp)

![A settlement above the pending amount is refused with the bundle message](../../docs/images/demo/settlement-refused-light.webp)

![A partial settlement recorded by bob](../../docs/images/demo/settlement-recorded-light.webp)

![Phone width](../../docs/images/demo/ledger-phone.webp)

![A signed-in user who is not a member gets the bundle 404](../../docs/images/demo/not-a-member.webp)
