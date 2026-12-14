# Symfony Flex recipe

## Table of contents

- [Status](#status)
- [Recipe contents (0.1)](#recipe-contents-01)
- [Without the published recipe](#without-the-published-recipe)
- [Submit to recipes-contrib](#submit-to-recipes-contrib)

## Status

Split Kit ships its recipe under
[`.symfony/recipe/nowo-tech/split-kit-bundle/0.1/`](../.symfony/recipe/nowo-tech/split-kit-bundle/0.1/)
(REQ-RECIPE-001). Flex applies a recipe only once it is published on a recipe endpoint
([symfony/recipes-contrib](https://github.com/symfony/recipes-contrib)). **Until then, `composer require` runs Flex's
auto-generated recipe**: it only adds the bundle to `config/bundles.php` (Flex rewrites that file without
`declare(strict_types=1);`) and creates no `config/packages/nowo_split_kit.yaml`. Follow
[Without the published recipe](#without-the-published-recipe) after the install.

`tests/Integration/DependencyInjection/FlexRecipeTest.php` keeps the recipe valid: the manifest registers the bundle
and copies `config/`, the configuration passes the strict tree and spells out the defaults only, and the next steps
are printed.

## Recipe contents (0.1)

| File | Purpose |
| --- | --- |
| `manifest.json` | Registers `Nowo\SplitKitBundle\NowoSplitKitBundle` for all environments; copies `config/` into the project |
| `config/packages/nowo_split_kit.yaml` | The configuration with its defaults, optional keys commented ([CONFIGURATION.md](CONFIGURATION.md)) |
| `post-install.txt` | The next steps: tables, `SplitOperations` / `SplitQueries` with a `SplitContext`, `nowo:split-kit:verify` |

The bundle has no routes in 0.1, so the recipe imports none.

## Without the published recipe

1. Keep `declare(strict_types=1);` at the top of `config/bundles.php` if your project uses it (Flex's rewrite drops it),
   and check the bundle line:

   ```php
   Nowo\SplitKitBundle\NowoSplitKitBundle::class => ['all' => true],
   ```

2. Optionally copy the configuration file of the recipe into your project (every key has a default). The package
   archive does not ship `.symfony/`; take it from the repository at the tag you installed (replace `v0.1.1` with it):

   ```bash
   base=https://raw.githubusercontent.com/nowo-tech/SplitKitBundle/v0.1.1/.symfony/recipe/nowo-tech/split-kit-bundle/0.1
   curl -fsSL -o config/packages/nowo_split_kit.yaml "$base/config/packages/nowo_split_kit.yaml"
   ```

   or write only the keys you change ([CONFIGURATION.md](CONFIGURATION.md)).

3. Continue with the tables and the access mapping ([INSTALLATION.md](INSTALLATION.md)).

## Submit to recipes-contrib

A maintainer step (not part of a release):

1. Fork [symfony/recipes-contrib](https://github.com/symfony/recipes-contrib).
2. Copy the `0.1/` folder to `nowo-tech/split-kit-bundle/0.1/` in the fork (same layout as other vendor recipes).
3. Open a PR following the [recipes-contrib contributing guide](https://github.com/symfony/recipes-contrib/blob/main/CONTRIBUTING.md).
4. Once merged, Flex applies the recipe on `composer require nowo-tech/split-kit-bundle` (contrib recipes need the
   project's consent, `composer config extra.symfony.allow-contrib true`).

Keep the folder here in sync with the published one; a configuration change that needs new recipe files gets a new
version folder (`0.2/`).
