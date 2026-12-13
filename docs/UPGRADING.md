# Upgrading

## Table of contents

- [To 0.1.0](#to-010)
  - [First release](#first-release)
  - [Tables](#tables)
  - [Configuration](#configuration)
  - [Breaking changes](#breaking-changes)
- [Planned: to 0.2.0](#planned-to-020)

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
