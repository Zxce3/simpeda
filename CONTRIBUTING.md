# Contributing to SIMPEDA

Bug reports and fixes are welcome.

## Before you start

- Open an issue first for anything larger than a small fix.
- Security problems go through [SECURITY.md](SECURITY.md), not public issues.

## Set up and check

Needs PHP 8.2+ with `curl`, and `unzip`.

```bash
composer install
composer check       # lint, PHPStan, build, tests
composer test:e2e    # real PocketBase, needs network
```

More is in the [Development](https://github.com/Zxce3/simpeda/wiki/Development) wiki page.

## Rules that matter

- Files after `src/api.php` may only declare functions and classes.
- Escape everything put into HTML. No inline event handlers.
- The public status page must not gain anything private.
- Never collect process lists, command lines or logs.

## Commits and pull requests

- Conventional commit messages (`feat:`, `fix:`, `docs:`…), one logical change each.
- Sign off every commit: `git commit -s`.
- Open the pull request against `master`. CI must pass.

By taking part you agree to the [code of conduct](CODE_OF_CONDUCT.md).
