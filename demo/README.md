# Split Kit Bundle demos

| Demo | Symfony | PHP | URL |
|---|---|---|---|
| `symfony8` | 8.2 | 8.5 | http://localhost:8272 |

```bash
make up-symfony8      # prints "Demo started at: http://localhost:8272"
make setup-symfony8   # composer install + database
make down-symfony8
```

- FrankenPHP **worker mode** by default (`FRANKENPHP_MODE=worker`: kernel kept alive, not reset between requests);
  `classic` in `.env` + recreate.
- Pages use **UiKit**'s demo platform layout and default theme (REQ-DEMO-014: no CSS framework, no CDN); the login and
  both forms are **FormKit** forms with the `demo` profile (REQ-DEMO-015); the submit rows are UiKit's `form_actions`
  partial (primary first).
- Version 0.1.0 of the bundle has no UI: the demo has its own controller and templates over the bundle's application
  services (`SplitQueries`, `SplitOperations`, always through `SplitContext::http()` with the signed-in username as
  actor). Demo users (password `demo`, demo only): `alice`, `bob`, `carol` (members of the ledger `weekend-trip`),
  `dave` (signed in, not a member: the bundle answers 404) and `admin` (`ROLE_ADMIN`, configured in
  `nowo_split_kit.security.manager_roles`).
- The port is bound to 127.0.0.1. MySQL 8.4 runs on the private Compose network (no published port, demo credentials).
- `make demo-smoke` from the repository root boots each demo in turn and expects HTTP 200 (REQ-TEST-011); the
  unauthenticated `/` answers 302 to the login, which the smoke check follows.
- `make test-e2e` and `make demo-screenshots` from the repository root run Playwright against the running demo.
