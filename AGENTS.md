# WebP Express — repository guide

This is the entry point for anyone working in this repository, human or AI.
It is written to be read by people first. OpenCode (and some other tools) also
load it automatically as persistent project context.

## What this project is

WebP Express is a WordPress plugin that converts JPEG/PNG images to WebP and
serves them to browsers that support it. PHP plus plain JavaScript, with no
compile or bundle step.

- The repository **is** the installable plugin. A clone can be dropped into
  `wp-content/plugins/` and activated; there is no build required.
- `vendor/` is committed so the plugin works on hosts without Composer.
- Primary distribution is the WordPress.org plugin directory (SVN). GitHub is
  the source repository and a manual-install option.
- There is a single publisher. Publishing notes are personal and Windows-first.

## Repository map

| Path | What it is | Ships to users? |
| --- | --- | --- |
| `webp-express.php` | Plugin bootstrap and header. `Version:` here is the source of truth. | yes |
| `lib/classes/` | `WebPExpress\*` classes (PSR-4; loaded by the autoloader in `webp-express.php`). | yes |
| `lib/options/` | Admin settings UI fragments, CSS, images and JS. | yes |
| `js/` | Hand-written admin/front-end JS. Versioned folders such as `js/0.16.0/` are cache-busting. | yes |
| `lib/wcfm/` | WebP Convert File Manager UI. `index.*` and `vendor.*` are **generated**; `wcfm-options.js` is hand-written. | yes |
| `web-service/`, `wod/`, `wod2/` | Standalone entry points for the cloud web service and on-demand conversion. | yes |
| `test/` | Image fixtures used at **runtime** by self-tests and debug links. Do not delete. | yes |
| `tests/` | PHPUnit unit tests. Development only. | no |
| `vendor/` | Committed runtime Composer packages. Do not hand-edit. | yes |
| `docs/` | Developer documentation, including the topic docs listed below. | no |
| `assets/` | WordPress.org directory artwork (banner, icon, screenshots). | not inside the plugin |
| `README.txt` | WordPress.org readme, including `Stable tag`. | yes |
| `README.md` | GitHub readme. | optional |

Watch the names: **`test/` is not `tests/`**. `test/` ships and is used at
runtime; `tests/` is the development suite.

## Common tasks

### Set up for development

Tests load `vendor-dev/autoload.php`, so development dependencies live in a
separate vendor directory and never touch the committed runtime `vendor/`.

```powershell
$env:COMPOSER_VENDOR_DIR = "vendor-dev"
composer install
Remove-Item Env:COMPOSER_VENDOR_DIR
```

`vendor-dev/` is gitignored. Do not use a plain `composer install` at the repo
root as your development setup — it would rewrite the committed `vendor/`.

### Run the unit tests

```powershell
composer test
```

That runs `vendor-dev/bin/phpunit`. If the Composer binary proxy does not
resolve on Windows, call the entry point directly:

```powershell
php vendor-dev\phpunit\phpunit\phpunit
```

The test framework is fairly new and coverage is intentionally being built up
gradually. When changing code, consider adding or extending a unit test for the
affected file when practical, especially when you are already working in that
area. Prefer writing the failing test case first, then the code/fix.

### Update the committed runtime vendor

This is a deliberate, committable change, not part of everyday coding:

```powershell
composer install --no-dev --optimize-autoloader
```

Then prune package docs and tests as described in `docs/development.md`, and
review the `vendor/` diff before committing.

## Rules of the road

- Never commit or push changes unless the user explicitly asks.
- Match the existing PHP style: 4-space indentation, opening brace on its own
  line, `WebPExpress\*` namespace, no `declare(strict_types=1)`.
- **PHP 5.6 is a hard requirement.** All runtime code (the plugin root, `lib/`,
  `wod/`, `wod2/`, `web-service/`) must parse and run on PHP 5.6. The plugin has
  300,000+ active installs and about 1.27% still run 5.6. Do not use `<=>`,
  `??`, scalar or return type declarations, arrow functions, `match`, nullsafe
  operators, or any later syntax. Committed `vendor/` also ships and runs on the
  host, so keep dependency updates 5.6-compatible too (todo 001). Tests are
  development-only and may use newer PHP.
- Do not introduce a build system, bundler, or new top-level layout without an
  explicit decision. The no-build-step property is intentional.
- Do not hand-edit `vendor/`, or the generated `lib/wcfm/index.*` and
  `vendor.*` assets. Update them through Composer or the File Manager build.
- Do not delete `test/` or rename its files casually; runtime self-tests and
  `.htaccess` debug links depend on the exact filenames.
- `docs/publishing-windows.md` is the canonical publishing guide.
  `docs/publishing-linux.md` is a fallback kept from a previous OS and is
  allowed to drift. Do **not** "sync" the two unless asked.
- Do not publish `changelog.txt` without a version release; Wordfence flags it.
- Keep documentation human-readable and split by topic. Prefer a new topic doc
  under `docs/` over growing this file indefinitely.

## Where to look

| Read this | When |
| --- | --- |
| `docs/development.md` | setting up, tests, updating `vendor/`, copying WCFM assets |
| `docs/publishing-windows.md` | preparing and publishing a release (canonical) |
| `docs/publishing-linux.md` | only when publishing from Linux; may be stale |
| `docs/regex.md` | changing the URL/HTML regexes used for rewriting |
| `docs/future.md` | packaging, CI and structure ideas; not yet implemented |
| `docs/todos/README.md` | internal engineering decisions, in priority order |
| `docs/triage/README.md` | the GitHub issue queue: priorities, clusters and dispositions |

If a document and the code disagree, trust the code, and open a todo in
`docs/todos/` rather than silently rewriting the document. Keep design rationale
in `docs/future.md`.

## Known inconsistencies (do not silently "fix")

These are tracked in `docs/todos/` and explained in `docs/future.md`:

- The plugin version appears in several places (todo 004). The publishing
  checklist also lists `lib/options/enqueue_scripts.php`, but that file uses an
  unrelated `$ver = '3'` cache-buster, not the plugin version.
- `composer.json` says MIT, the plugin header says GPL2, and `LICENSE` is GPLv3
  (todo 005).
- `vendor/rosell-dk/webp-convert` ships a PHP 7-only file (`Wpc.php`) while the
  package declares PHP 5.6 support. Fix it upstream; do not patch `vendor/` by
  hand (todo 001).
- `tests/` (development) versus `test/` (runtime fixtures) (todo 010).

## For AI agents

Treat the "Where to look" table as routing: before changing an area, read its
topic document. This file is the map, not the manual.

Open issues are tracked in `docs/todos/README.md`. Check the P0/P1 list before
release or compatibility work.

OpenCode does not use Claude Code's `@path` import syntax in `AGENTS.md`. Its
documented mechanisms are: plain "read this before…" instructions (best
effort), nested `AGENTS.md` files that load when the agent reads that area, the
`instructions` array in `opencode.jsonc` (deterministic, always loaded), and
`references` for external directories. If a Claude Code `CLAUDE.md` is added,
have it import this file with `@AGENTS.md` so both tools stay aligned.
