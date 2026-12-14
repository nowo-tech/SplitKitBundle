# Demo with FrankenPHP (worker mode)

## Table of contents

- [Run it in development](#run-it-in-development)
- [What the demo shows](#what-the-demo-shows)
- [Run it in production mode](#run-it-in-production-mode)
- [Services](#services)
- [PHP version policy](#php-version-policy)
- [Worker and classic mode](#worker-and-classic-mode)
- [Development tools](#development-tools)
- [Bundle registration](#bundle-registration)
- [Makefile targets](#makefile-targets)
- [Timeouts](#timeouts)
- [Troubleshooting](#troubleshooting)

## Run it in development

```bash
cd demo/symfony8
make up       # http://localhost:8272 (bound to 127.0.0.1); creates the schema and the demo ledger
make setup    # composer install + database schema
make seed     # app:demo:reset (idempotent): ledger weekend-trip, alice / bob / carol, one expense
make reset    # app:demo:reset --purge: wipe the ledger and create it again
make down
```

From the repository root: `make -C demo up-symfony8`, `make test-e2e`, `make demo-screenshots`, `make demo-smoke`.

## What the demo shows

- **Ledger** `weekend-trip` (EUR, 2 decimals) with alice, bob and carol and one expense of **100,01 EUR paid by alice,
  split equally: 33,34 / 33,34 / 33,33** (largest remainder, ties by ref byte order). Balances: alice +66,67, bob
  −33,34, carol −33,33.
- **Home page** (`/`, `src/Controller/DemoController.php`): balances, suggested transfers, expenses and settlements
  from `SplitQueries`; a FormKit form to **add an equal expense** (amount typed as `24,50`, parsed with
  `MinorAmountParser`) and one to **record a settlement**, prefilled from a suggested transfer, with a hidden
  idempotency key generated per render (posting twice is a replay). A settlement above the pending amount shows the
  bundle's `SPLIT_007` message. Every call uses `SplitContext::http()` with the signed-in user as actor; every POST has a
  CSRF token.
- **Users** (password `demo`, demo only): `alice`, `bob`, `carol` (members), `dave` (signed in, not a member: the
  bundle answers "not found"), `admin` (`ROLE_ADMIN` = `nowo_split_kit.security.manager_roles`). The login is a FormKit
  form.
- **Console** (inside `make shell`): `bin/console nowo:split-kit:ledger:show weekend-trip`,
  `bin/console nowo:split-kit:verify`.

## Run it in production mode

The image is the same; the environment decides:

1. Copy `.env.example` to `.env` and set `APP_ENV=prod`, `APP_DEBUG=0`, `FRANKENPHP_MODE=worker` and a real
   `DATABASE_URL`.
2. Install without dev packages and warm the cache:

   ```bash
   docker compose run --rm --no-deps --entrypoint composer php install --no-dev --optimize-autoloader --no-interaction
   docker compose run --rm --no-deps --entrypoint php php bin/console cache:warmup --env=prod
   ```

3. Start it: `docker compose up -d`. The entrypoint keeps `docker/frankenphp/Caddyfile` (worker mode). Hot Reload, Twig
   Inspector, the Web Profiler and the Debug bundle are registered for `dev` / `test` only.
4. Put the server behind your TLS proxy, or set `SERVER_NAME` to your domain so Caddy obtains a certificate.

## Services

| Service | Image | Notes |
| --- | --- | --- |
| `php` | `dunglas/frankenphp:1-php8.5-alpine` | Symfony 8.2; the bundle mounted from the repository root through a Composer path repository; public DNS servers pinned for Composer |
| `db` | `mysql:8.4` (no host port, REQ-DEMO-006) | Demo credentials on the private Compose network (nothing secret in the repository) |

## PHP version policy

Symfony 8 demos run on the **newest PHP minor published in the official FrankenPHP images** that the demo's
`require.php` (`>=8.4,<8.7`) allows: today PHP **8.5**. The demo pins Symfony `8.2.*` (`extra.symfony.require`,
REQ-DEMO-012). When FrankenPHP ships a newer PHP and the constraint allows it, the image moves in a follow-up change
(REQ-DEMO-010).

## Worker and classic mode

`FRANKENPHP_MODE` lives in `.env` (template `.env.example`, default `worker`) and Compose passes it to the container;
it is not baked into the image.

- `worker` (default): `docker/frankenphp/Caddyfile`, `php_server { hot_reload; worker { file /app/public/index.php;
  watch } }`. The kernel boots once and is kept alive between requests, **without a kernel reset**: the setting the
  bundle is built and tested for ([FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)).
- `classic`: the entrypoint uses `docker/frankenphp/Caddyfile.dev` (plain `php_server { hot_reload }`, one process per
  request).

Switch by editing `.env` and recreating the container (`docker compose up -d`); a plain `restart` does not reload the
environment and no rebuild is needed. `APP_SECRET` is generated into `.env` by the entrypoint on the first start.

## Development tools

| Tool | Package (`require-dev`) | Registered for |
| --- | --- | --- |
| Web Profiler (toolbar, `/_profiler`) | `symfony/web-profiler-bundle` | `dev`, `test` |
| Debug (`dump()` server) | `symfony/debug-bundle` | `dev` |
| Nowo Twig Inspector | `nowo-tech/twig-inspector-bundle` | `dev`, `test` |
| Nowo Hot Reload (`config/packages/dev/nowo_hot_reload.yaml`) | `nowo-tech/hot-reload-bundle` | `dev`, `test` |

`config/packages/dev/twig.yaml` turns the Twig cache off and `docker/php-dev.ini` sets `opcache.revalidate_freq=0`, so
changes show on refresh.

## Bundle registration

```php
// demo/symfony8/config/bundles.php
Nowo\SplitKitBundle\NowoSplitKitBundle::class => ['all' => true],
```

`config/packages/nowo_split_kit.yaml` keeps the bundle defaults (attribute mapping on the default connection,
settlements capped and keyed, deny by default) and adds one manager role, `ROLE_ADMIN`. The bundle prepends its
read-only mapping; the entrypoint creates the tables with `doctrine:schema:update`. The shell is UiKit's demo layout
with its default theme (no CSS framework, no CDN; REQ-DEMO-014); the forms use FormKit (REQ-DEMO-015), actions primary
first.

## Makefile targets

`make -C demo/symfony8 help` lists them: `up`, `down`, `restart`, `build`, `ensure-up`, `install`, `setup`,
`db-schema`, `shell`, `logs`, `cache-clear`, `update-bundle`, `update-deps` (REQ-MAKE-008), `test` (container, Twig
and `nowo:split-kit:verify`), `test-coverage` (the same: the demo has no PHPUnit suite), `verify` (HTTP 200),
`seed`, `reset`, `release-check` (`update-bundle`, `test`, `verify`), `test-e2e`, `demo-screenshots`.

## Timeouts

The bundle makes no outbound HTTP call and runs no subprocess; every demo request is one short write unit (a ledger
lock and a handful of rows), so the FrankenPHP and PHP defaults are kept. Long erasures and purges belong on the
console. The database lock-wait timeout bounds a write that waits for another writer of the same ledger
([CONCURRENCY.md](CONCURRENCY.md)).

## Troubleshooting

- `Demo not ready (HTTP 000)` right after `make up`: the first `composer install` runs inside the container; wait and
  run `make up` again.
- Composer DNS errors on WSL: the Compose file pins public DNS servers for the `php` service.
- The e2e tests start from `make reset`; run them with one worker (`--workers=1`) because they share the ledger.
- Changes not visible in worker mode: `watch` restarts the workers on file changes; if a change is still not picked
  up, switch to `FRANKENPHP_MODE=classic` and recreate the container.
- No toolbar: check `APP_ENV=dev` and `APP_DEBUG=1` in `.env`, then recreate the container.
