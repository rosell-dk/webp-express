# 014 — Store the main configuration in the database (site option)

**Priority:** P1
**Status:** in progress (0.26.0: introduce DB storage; finishing touches in 0.27.0)
**Type:** code, docs
**Opened:** 2026-12-28

## Problem

The main configuration is stored in a JSON file
(`wp-content/webp-express/config/config.[hash].json`). That has caused a
recurring class of support problems: saves failing on file permissions
(#334), non-atomic whole-file rewrites that can race or corrupt, settings
lost when a site is migrated without the `wp-content/webp-express`
folder, and a secret-bearing file (converter API keys, web-service
whitelist) sitting in a web-accessible directory (the CVE-2025-11379
class). It is also the odd one out in the WordPress ecosystem (#283):
theme installers and Composer-managed installs cannot preconfigure the
plugin through the standard options API.

The 2019 blocker for a database move is gone: the standalone scripts
(`webp-on-demand.php`, `webp-realizer.php`) read only the generated
`wod-options.json` snapshot and never bootstrap WordPress, while every
reader of the *main* config runs inside WordPress (options page, Bulk
Convert, upload hooks, File Manager, WP-CLI, cron, migrations, and the
web service, which is included from an `init` hook).

## Decision (2026-12-28)

- The main config moves to a **site option** (`webp-express-config`,
  via `get_site_option()`/`update_site_option()`). Always the site
  option - never the per-blog option - so the current semantics of one
  shared config for the whole network are preserved in both
  network-activated and per-site-activated multisite.
- `wod-options.json` stays a generated file (the standalone scripts
  need it); it is regenerated from the config on every save, as today.
- 0.26.0 is the transition release:
  - `Config::loadConfig()` reads the database first, then falls back to
    the legacy file. The fallback covers the window between the plugin
    update and the migration running (front-end requests happen before
    the admin-side migration), and configs created by older versions.
  - Migration 22 copies the legacy file config into the site option
    (values preserved verbatim, placement normalized for safety).
  - Saves write only to the database. The legacy file is left dormant
    in 0.26.0 (a downgrade to 0.25.x finds the settings as of the
    update, instead of nothing).
  - No file *mirror* writes: direct upgraders (e.g. 0.25.19 → 0.27.0)
    never pass through a transition release anyway - what protects them
    is the dual-read plus the sequential migrations shipped in the
    target release's codebase, not intermediate releases. A mirror
    would also re-couple saves to file permissions (the very failure
    class this move removes) and create two competing sources of truth.
- 0.27.0 finishes: migration 23 deletes the dormant legacy file once
  DB storage has proven itself. A direct 0.25.19 → 0.27.0 upgrade runs
  19→…→23 in one request (22 copies, 23 deletes), so no install is
  stranded by skipping 0.26.0.

## Tasks

- [x] `Config`: DB load/save helpers, dual-read `loadConfig()`,
      `hasStoredConfig()`, DB-only `saveConfigurationFile()`.
- [x] Migration 22 (copy file → site option); bump migration version.
- [x] Update direct config-file accesses: page-messages, submit error
      text, self-tests, self-test log line, uninstall cleanup.
- [x] Unit tests (separate-process site-option stubs): DB precedence,
      file fallback, unchanged-value save success.
- [x] Verify live: file→DB migration with sentinel values, save writes
      DB only, multisite docker scenarios, sequential 18→22 upgrade.
- [x] Changelog entries (settings now stored in the database;
      preconfiguration via the `webp-express-config` site option).
- [ ] 0.27.0: migration 23 deletes the dormant legacy config file.

## Notes

- Implemented 2026-12-28: `wod-options.json` is only generated when
  actually needed (`Config::isWodOptionsFileNeeded()`, used by both save
  funnels; otherwise any wod-options files are removed best-effort).
  The identification problem (which server serves *images* - dual
  Apache-PHP/nginx-images setups cannot be proven from the save
  request's server variables, and the existing
  `WodConfigLoader::isNginxHandlingImages()` / script waivers /
  `PlatformInfo` are request-time heuristics) is solved fail-safe:
  the file is kept unless both redirection options are off, the server
  software is positively Apache/LiteSpeed, **and** the stored HTTP
  capability probes (`modRewriteWorking` - now stored too - and
  `passThroughEnvWorking`) both positively pass, which proves the
  serving stack processes our `.htaccess` rules. Residual: installs
  with a redirection enabled still carry converter API keys in the
  file (unavoidable without a WordPress bootstrap in the wod scripts);
  randomized filename + config-dir guards remain the mitigation there.
- Out of scope: Pantheon-style read-only `wp-content` (#481) - the wod
  snapshot, cache and logs still need a writable directory.
- Out of scope: the stale `EwwwTools` direct writes to the old
  predictable `config.json` filename (pre-existing, CVE-era leftover).
- The `webp-express-config-hash` option (wod filename obfuscation)
  stays - `wod-options.json` still contains converter keys.
