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
| `lib/migrate/` | One-time migrations, run from `AdminInit::runMigrationIfNeeded()` when `WEBPEXPRESS_MIGRATION_VERSION` is bumped. Also used to queue one-time global admin messages that come with a new release. | yes |
| `web-service/`, `wod/`, `wod2/` | Standalone entry points for the cloud web service and on-demand conversion. | yes |
| `test/` | Image fixtures used at **runtime** by self-tests and debug links. Do not delete. | yes |
| `tests/` | PHPUnit unit tests. Development only. | no |
| `scripts/` | Development-only helpers: `sync-to-svn.ps1` mirrors the source into the WordPress.org SVN working copy, `copy-wcfm.ps1` copies a webp-convert-filemanager build into `lib/wcfm/`. Both are dry-run by default and never commit. | no |
| `docker/` | Development-only Docker test environments, named after the aspect each focuses on (`apache`, `release-test`, `nginx`, `litespeed`, plus the eight `multisite-*` scenario environments) with an on-demand WP-CLI service. See `docker/README.md`. | no |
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

The suite includes `Php56CompatibilityTest`, a source guard keeping the runtime
tree PHP 5.6-compatible (#672). `composer phpcompat` runs a deeper PHPCS +
PHPCompatibility scan; `docs/development.md` also documents a real PHP 5.6
Docker lint.

### Update the committed runtime vendor

This is a deliberate, committable change, not part of everyday coding:

```powershell
composer install --no-dev --optimize-autoloader
```

Then prune package docs and tests as described in `docs/development.md`, and
review the `vendor/` diff before committing.

## Working on issues

Work is issue-driven for changes that matter to users and belong in a release
message; minor internal changes do not need an issue. If there is no GitHub
issue for such a change, create one first — it gives people a place to comment
and makes the change easy to link from release notes. Changes to the committed
`vendor/` ship to users, so treat dependency updates as user-facing too.

### Branches and pull requests

Do not work directly on `master` or `next`. When beginning work on an issue,
create a new branch from `next` (for example `698-generation-result`) and do
the work there. When the work is ready for code review, push the branch and
open a pull request targeting `next`. Do not commit directly to `master` or
`next`; changes reach them through pull requests.

Use this workflow for bug reports and compatibility issues. Only do one step at
a time:

1. **Analyse first.** Read the issue and any linked issues. Locate the
   failing code, check when it was introduced (`git log` / `git blame`), and
   reproduce the problem with the relevant PHP version. Determine the blast
   radius.
2. **Comment the findings on the issue.** Post a concise analysis covering the
   root cause, relevant files and lines, verification performed, user-facing
   impact, and proposed fix direction.
3. **Add or update a regression test first if appropriate.** Run it and confirm
   it fails for the right reason (red) before fixing. Tests live in `tests/`
   and run on dev PHP; if the bug cannot be reproduced there (for example a
   PHP 5.6 parse error while tests run on PHP 8), a source-level compatibility
   guard is needed instead (see #672).
4. **Fix the code.** Make the smallest change that addresses the root cause,
   preserve existing behaviour, keep runtime code PHP 5.6-compatible, and
   follow the surrounding style.
5. **Verify.** Run `composer test`, at minimum the focused test file. For
   `vendor/` updates follow `docs/development.md` and review the diff.
6. **Record user-facing changes in the release notes.** Add an entry under the
   upcoming release heading in `docs/release-notes.md` and to the `README.txt`
   changelog, in the style of previous entries: issue reference, a
   plain-language explanation of the bug and the fix, and credit to the
   reporter. These entries become the next release's notes. Minor internal
   changes (tests, CI, docs, refactors) do not need an entry.
7. **Stage, do not commit.** Stage only the relevant files and propose a
   compact commit message. Do not create the commit unless explicitly asked;
   on approval, commit exactly as proposed. A multi-commit plan is fine, but
   stage one commit at a time: show the staged changes and the message, wait
   for approval, commit, then stage the next. Exception: minor documentation
   and maintenance changes (to `AGENTS.md`, release notes, triage docs and
   similar) may be committed right away without approval.
8. **Comment the result on the issue when it is closed.** When the fix is
   merged into `next` through a pull request with a `Closes #N` reference
   (GitHub then closes the issue), post a comment describing what was made:
   the fix in plain language, the regression tests, the verification
   performed, and a workaround to use until the fix is released. This
   complements the analysis comment from step 2 and gives the reporter a
   closure summary that is easy to link from release notes.

Priorities come from `docs/triage/README.md` (P0 before P1; P2 only when those
are clear). If the fix needs an engineering decision rather than just a code
change, record the decision on the GitHub issue itself.

When writing in forums or on GitHub (issue comments, PR descriptions,
discussions, release notes, etc.), end the message with a brief disclosure that
it was written with AI and name the model used. Normally place this as the last
line of the message. Example:

`_Written with AI assistance (model: SubQ Savant 1.4 Free, provider: opencode)._`

Commit messages are deliberately compact: a short imperative subject and a
brief body only when it adds context. Every commit references an issue: use
`Closes #123` when the commit closes an issue, otherwise `Refs #123`. When a
commit touches only Markdown files, `[no-ci]` may be added to the message.
Also end commit messages by stating that it was written with AI assistance and
the model used.

Useful commands:

```powershell
# Create an issue when none exists, and comment findings on it (requires auth)
gh issue create --repo rosell-dk/webp-express --title "..." --body-file <file>
gh issue comment <number> --repo rosell-dk/webp-express --body-file <file>

# Start an issue branch from next and open its pull request towards next
git switch -c <issue-number>-<short-name> next
gh pr create --repo rosell-dk/webp-express --base next --title "..." --body-file <file>
```

## Rules of the road

- Never commit or push changes unless the user explicitly asks, apart from
  the minor documentation/maintenance exception in the issue workflow. When
  work is ready, suggest the commit and its message so approval can be a
  single word. For a series of commits, stage and approve one commit at a
  time.
- Issue-first for user-facing changes: create or find a GitHub issue before
  starting work (see "Working on issues").
- Match the existing PHP style: 4-space indentation, opening brace on its own
  line, `WebPExpress\*` namespace, no `declare(strict_types=1)`.
- **PHP 5.6 is a hard requirement.** All runtime code (the plugin root, `lib/`,
  `wod/`, `wod2/`, `web-service/`) must parse and run on PHP 5.6. The plugin has
  300,000+ active installs and about 1.27% still run 5.6. Do not use `<=>`,
  `??`, scalar or return type declarations, arrow functions, `match`, nullsafe
  operators, or any later syntax. Committed `vendor/` also ships and runs on the
  host, so keep dependency updates 5.6-compatible too (#672). Tests are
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
- Maintain `docs/release-notes.md` with notes for the upcoming release only
  (headline `X.Y.Z (upcoming)`). Update it whenever an issue is closed — the
  closing commit should add the entry. When a bundled library (e.g.
  webp-convert) is updated, summarize its upstream release notes in a
  dedicated section; link the upstream release rather than copying it, and
  never write upstream issue numbers as bare `#nnn` (they would link to this
  repo's issues).
- Credit the people behind the release — contributors and issue reporters
  alike, including reports from the WordPress.org support forum and
  contributors to bundled libraries. Credits go in both `docs/release-notes.md`
  and the `README.txt` changelog. In `README.txt` only, also write where the
  credited person comes from, when it can be found (GitHub profile location,
  forum profile, website). Never guess a country; omit it when unknown. Do not
  add countries to `docs/release-notes.md`.
- Keep documentation human-readable and split by topic. Prefer a new topic doc
  under `docs/` over growing this file indefinitely.

## Where to look

| Read this | When |
| --- | --- |
| `docs/development.md` | setting up, tests, updating `vendor/`, copying WCFM assets |
| `docker/README.md` | starting a local WordPress (Apache or nginx) with the plugin mounted, and running WP-CLI against it |
| `docs/publishing-windows.md` | preparing and publishing a release (canonical) |
| `docs/publishing-linux.md` | only when publishing from Linux; may be stale |
| `docs/regex.md` | changing the URL/HTML regexes used for rewriting |
| `docs/paths.md` | touching anything that handles absolute paths, `DOCUMENT_ROOT`, image roots or the sanity checks |
| `docs/generated-files-foundation.md` | touching the generated-files foundation, capability test results, drift baseline (#659), the paths-used-in-htaccess record or CacheMover's generation-time definitions |
| `docker/README.md` | verifying against a real WordPress (rewrite rules, direct delivery, multisite, LiteSpeed): the `apache`/`release-test`/`nginx`/`litespeed` environments and the eight multisite scenarios |
| `docs/future.md` | packaging, CI and structure ideas; not yet implemented |
| GitHub issues (labels `P0`/`P1`/`P2`) | internal engineering decisions and open work; `docs/todos/README.md` is only the old-todo-number index |
| `docs/triage/README.md` | the GitHub issue queue: priorities, clusters and dispositions |

If a document and the code disagree, trust the code, and open a GitHub
issue rather than silently rewriting the document. Keep design rationale
in `docs/future.md`.

## Known inconsistencies (do not silently "fix")

These are tracked in the linked issues and explained in `docs/future.md`:

- The plugin version appears in several places (#674). The publishing
  checklist also lists `lib/options/enqueue_scripts.php`, but that file uses an
  unrelated `$ver = '3'` cache-buster, not the plugin version.
- `composer.json` says MIT, the plugin header says GPL2, and `LICENSE` is GPLv3
  (#675).
- `tests/` (development) versus `test/` (runtime fixtures) (decided: do not rename; see `docs/todos/README.md`).

## For AI agents

Treat the "Where to look" table as routing: before changing an area, read its
topic document. This file is the map, not the manual.

You are invited to improve this file when you see real value - clearer
routing, facts an agent needs that are not written anywhere else - but keep
it lean: do not bloat it, and do not move content here that belongs in a
topic document.

Open issues are tracked in the GitHub issue queue (labels `P0`/`P1`/`P2`); `docs/todos/README.md` only maps old todo numbers to issues. Check the P0/P1 issues before release or compatibility work.

OpenCode does not use Claude Code's `@path` import syntax in `AGENTS.md`. Its
documented mechanisms are: plain "read this before…" instructions (best
effort), nested `AGENTS.md` files that load when the agent reads that area, the
`instructions` array in `opencode.jsonc` (deterministic, always loaded), and
`references` for external directories. If a Claude Code `CLAUDE.md` is added,
have it import this file with `@AGENTS.md` so both tools stay aligned.
