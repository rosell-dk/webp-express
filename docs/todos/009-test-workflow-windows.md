# 009 — Test workflow on Windows

**Priority:** P2
**Status:** open
**Type:** investigate, docs
**Opened:** 2026-12-11

## Problem

The unit tests require `vendor-dev` (`tests/bootstrap.php` requires
`vendor-dev/autoload.php`), and `vendor-dev/` is not installed in a fresh
checkout. `composer test` runs `vendor-dev/bin/phpunit`; on Windows the Composer
binary proxy may not resolve without the `.bat` wrapper.

Expected setup:

```powershell
$env:COMPOSER_VENDOR_DIR = "vendor-dev"
composer install
Remove-Item Env:COMPOSER_VENDOR_DIR
```

Then `composer test`, with a fallback of
`php vendor-dev\phpunit\phpunit\phpunit`.

## Direction

Verify one canonical command on a clean Windows checkout and document it.

## Tasks

- [ ] Run the setup and test command on a clean checkout.
- [ ] If `composer test` fails, change the script to
      `@php vendor-dev/phpunit/phpunit/phpunit`.
- [ ] Document the canonical command in `AGENTS.md` and `docs/development.md`.

## Notes

The declared PHP floor applies to runtime code, not to PHPUnit, which requires a
newer PHP on the development machine.
