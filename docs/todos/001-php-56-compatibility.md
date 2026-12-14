# 001 — PHP 5.6 compatibility

**Priority:** P0
**Status:** in progress
**Type:** code, tooling
**Opened:** 2026-12-11

## Problem

The plugin has 300,000+ active installs and about 1.27% still run PHP 5.6, so
runtime code must parse and run on 5.6.

First-party violations:

- A spaceship operator (`<=>`, PHP 7.0) in `lib/classes/WodConfigLoader.php`
  was found and fixed.
- Trailing commas in function calls (PHP 7.3) in
  `lib/classes/BiggerThanSourceDummyFilesBulk.php`, introduced 2021 in 71d0eb4,
  found 2026-12-14 by a real PHP 5.6 lint and fixed (#639). The original syntax
  scan missed them: regex checks for PHP 7.0 operators/types do not catch
  trailing commas.

Committed dependency violation — **resolved**: fixed upstream in webp-convert
2.9.7; the committed `vendor/` was updated 2026-12-14 (#635). Original problem:

- `vendor/rosell-dk/webp-convert/src/Convert/Converters/Wpc.php` uses scalar
  parameter and return type declarations (`string $ip`, `: bool`, `: array`),
  which are PHP 7.0 syntax. The package's `composer.json` claims
  `"php": "^5.6 | ^7.0 | ^8.0"`, so this is an upstream inconsistency.
- The trigger is not only conversion: `WebPConvert::getConverterOptionDefinitions()`
  instantiates every converter, including `wpc`, and it is called by
  `WCFMApi::processConversionSettings()`. That is the backend of the WebP
  Express Conversion Browser (admin-ajax `webpexpress-wcfm-api`). On PHP 5.6,
  opening the File Manager therefore hits a fatal parse error, regardless of
  which converters are enabled.
- Sites that never open the File Manager and never reach `wpc` during
  conversion are unaffected.

## Direction

Treat 5.6 as a hard floor: violations are bugs, not a fuzzy target. Add an
automated compatibility check so this cannot regress.

## Tasks

- [x] Replace `<=>` with a 5.6-compatible descending comparison.
- [x] State the 5.6 requirement in `AGENTS.md`.
- [x] Fix `Wpc.php` upstream in `rosell-dk/webp-convert` and update the
      committed `vendor/` copy. Done: released in webp-convert 2.9.7, vendor
      updated 2026-12-14 (#635). Verified with a real PHP 5.6 lint.
- [x] Add PHPCompatibility (PHP_CodeSniffer) as a dev tool, covering
      first-party runtime paths and the committed `vendor/`, but excluding
      build-time-only tooling (see Notes). Done 2026-12-14: `composer phpcompat`
      (`phpcs.xml.dist`) plus a PHPUnit source guard
      `tests/unit/Php56CompatibilityTest.php` that runs with `composer test`.
- [ ] Wire `composer ci` (validate + tests + phpcompat) into hosted CI (no CI
      in this repo yet; see `docs/future.md`).
- [ ] Decide whether tests may use newer syntax (they run on dev PHP, not on
      WordPress hosts).

## Notes

Committed `vendor/` packages also ship and run on the host. When updating
dependencies, confirm the minimum host PHP version still works, and prefer an
upstream fix over patching `vendor/`. `tests/` is development-only and may use
newer PHP; the runtime tree may not.

Exception — build-time-only tooling: `vendor/composer/installers` is a Composer
plugin that only executes during `composer install/update` on the dev machine;
it is never loaded on the host. Since 2.4.0 it requires PHP `^7.2` and uses
PHP 7+ syntax, so the compatibility scan must exclude it. It was bumped from
1.12.0 because of security advisory GHSA-cq4x-wmwc-7frq (#638). That bump also
required `"platform-check": false` in `composer.json`, because Composer's
generated platform check otherwise gates the runtime autoloader on PHP 7.2.
When updating dependencies, check the generated `vendor/composer/` files for
new host-side PHP requirements, not just the package code.

Compatibility guards (added 2026-12-14): the PHPUnit guard is the fast everyday
check; PHPCS (`composer phpcompat`) is the deeper one and also catches trailing
commas in calls (#639), which the PHPUnit patterns miss. Verified false
positives are handled narrowly: `random_bytes()` in `Paths.php` is guarded by
`function_exists()` with a 5.6 fallback (inline `phpcs:ignore`), and the
intentional legacy `ini_get('safe_mode')` check in committed
`vendor/rosell-dk/exec-with-fallback` is excluded in the ruleset (do not
hand-edit vendor). See `docs/development.md` for the commands, including the
authoritative real-PHP-5.6 Docker lint.
