# PSR compliance

Package: `nowo-tech/split-kit-bundle` (`symfony-bundle`)

| PSR | Status | Notes |
| --- | --- | --- |
| PSR-1 / PER Coding Style (PSR-12 successor) | **Adopted** | PHP-CS-Fixer (`@PER-CS` + `@PER-CS:risky`, `@Symfony`), `make cs-check` in CI |
| PSR-4 Autoloading | **Adopted** | `Nowo\SplitKitBundle\` maps to `src/`, `Nowo\SplitKitBundle\Tests\` to `tests/` |
| PSR-3 Logger | **Adopted** | Channel `split_kit`; static messages with structured context (operation, ledger ref, ids, counts, error code); never a label, note or reason; default audit sink |
| PSR-14 Event dispatcher | **Adopted** | Domain events are plain classes dispatched after the commit (value objects and ids only); the access check is a named Symfony event |
| PSR-20 Clock | **Adopted** | Fact timestamps, the void window and the idempotency TTL read an injected clock (`MockClock` in tests) |
| PSR-11 Container | **N/A** | No service locator; every collaborator is injected, no service pulls the container |
| PSR-6 / PSR-16 Cache | **N/A** | No cache and no memo ([FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md)) |
| PSR-7 / PSR-15 / PSR-17 / PSR-18 | **N/A** | No HTTP in 0.1: no controller, no outbound call |
