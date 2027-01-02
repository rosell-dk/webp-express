# Future structure and packaging ideas

Status: **partially implemented.** The SVN sync step of option A is done
(`scripts/sync-to-svn.ps1`, issue #640); the rest is still options and decisions.
This records them so they are not re-litigated from scratch. Update it when a
direction is chosen or an item is done. Actionable items and their priority live
in the GitHub issue queue (labels `P0`/`P1`/`P2`).

## Decisions so far

- **One repository.** The source repo is also the installable plugin. A separate
  `webp-express-dev` source repo with `webp-express` as a generated artifact was
  considered and rejected: it fragments issues and pull requests, adds CI and
  lock-file overhead, and duplicates the SVN artifact that WordPress.org already
  provides.
- **Keep the no-build-step property.** A clone stays directly installable.
- **Keep `vendor/` committed** for now. This is a deliberate trade: the plugin
  works on hosts without Composer, at the cost of larger diffs.
- **Dev-only tooling may live in the repo.** The source repo already contains
  `tests/`, `docs/` and `scripts/`; Docker test environments are no different.
  The installable-plugin property is protected by the packaging exclude list,
  not by keeping development files elsewhere. They live in `docker/` and are
  excluded from the release artifact.
- **Packaging is manual today.** The next structural change should be an explicit
  release boundary, not a build-required layout.

## Target release artifact

Ship:

`webp-express.php`, `README.txt`, `LICENSE`, `lib/`, `js/`, `web-service/`,
`wod/`, `wod2/`, `test/`, `vendor/` (runtime only), and optionally `README.md`.

Exclude:

`.git*`, `.github/`, `tests/`, `docs/`, `docker/`, `phpunit.xml.dist`,
`composer.lock`, `opencode.jsonc`, `drafts/`, `vendor-dev/`, `.vscode/`, and
editor/CI config. `composer.json` is optional; it is harmless to keep.

Must **not** exclude `test/`. Those images are runtime fixtures used by
`TestRun`, `SelfTestHelper`, `HTAccess` debug links and
`KeepEwwwSubscriptionAlive`.

Resolved: `assets/` is WordPress.org directory artwork and belongs at the SVN
repository root, next to `trunk/` and `tags/` — it already lives there. The old
copy-everything-into-trunk flow also created a duplicate `trunk/assets/`;
`scripts/sync-to-svn.ps1` now syncs artwork to the root only and removes the
trunk duplicate (issue #640). The same script stopped shipping `docs/` and
vendor dev leftovers (`docs/`, `tests/`, `.github/` inside vendor packages).

## Packaging options

- **A. One packaging script** (PHP or Node, cross-platform). One explicit
  include/exclude list, prunes `vendor/`, reads the version from the plugin
  header, writes a zip, and optionally verifies the contents. Replaces the
  per-OS copy steps and the duplicated exclude lists.
  **First piece implemented:** `scripts/sync-to-svn.ps1` (PowerShell, Windows —
  the canonical publishing environment). It mirrors the source into SVN trunk
  with one exclude list, syncs `assets/` to the SVN root, stages svn add/delete,
  verifies required/forbidden paths, and never commits. Dry-run by default.
  Still missing from A: zip creation (the "TESTING zip" step is still manual)
  and a cross-platform variant.
- **B. `.distignore` + `wp dist-archive`.** WordPress ecosystem standard, one
  list, less custom code. Needs WP-CLI and the dist-archive package; vendor
  pruning may need a small wrapper.
- **C. `.gitattributes` with `export-ignore`.** Makes the GitHub "Download ZIP"
  clean and installable, which is exactly what `README.md` tells people to use.
  No tooling. Does not affect the SVN path and does not prune `vendor/`.

**Order of adoption:** start with **C** — it is the cheapest, fixes the GitHub
install path immediately, and seeds the exclude list for later work. Then take
**A** when the next manual publish makes the cost obvious. Choose **B** instead
of A only if WP-CLI is already part of the workflow. C is complementary to A/B,
not a replacement.

Rejected: **D** (`src/` plus `dist/`, no committed vendor) and **E** (separate
dev and artifact repos). Both break or complicate the "clone and drop into
`wp-content/plugins`" property, or add more infrastructure than this project
needs.

## CI and publishing

Target pipeline: tag → `composer install --no-dev` in a staging directory → run
tests → build zip → verify contents → deploy to WordPress.org SVN → GitHub
release.

Prerequisites and open questions:

- Commit `composer.lock` (currently gitignored) if builds should be reproducible.
- Decide whether `vendor/` stays committed. A CI build that assembles `vendor/`
  makes the committed copy redundant; that is a separate, larger decision.
- Artifact verification: must contain `test/` and `vendor/autoload.php`; must not
  contain `tests/`, `docs/`, `.git*`, `opencode.jsonc`, `composer.lock`, or
  `phpunit.xml.dist`. Bundled binaries must stay executable: git mode `100755`
  and `svn:executable` in SVN (the sync script maps one to the other; issue #641).
- A build manifest mapping each artifact back to a source commit SHA.
- Credentials for the SVN deploy, and branch protection for the tag.

There are no GitHub Actions workflows today; `.github/` contains only
`FUNDING.yml`.

## Version single source

Real locations:

- `webp-express.php` header `Version:` (source of truth)
- `README.txt` `Stable tag`
- `lib/classes/ConvertHelperIndependent.php` (user-agent string)

The publishing checklist also lists `lib/options/enqueue_scripts.php`, but that
file uses `$ver = '3'` as a cache-buster, not the plugin version. Treat that
checklist item as stale.

Future: a bump script that updates the three real locations, and a packaging
step that reads the header instead of duplicating the version.

## Metadata to reconcile

- PHP: 5.6 is the hard floor (300,000+ active installs, about 1.27% on 5.6). A
  `<=>` in `WodConfigLoader.php` was a violation and has been fixed. The
  committed `webp-convert` copy also ships a PHP 7-only file (`Wpc.php`) despite
  declaring 5.6 support; see #672. Add a PHPCompatibility check so neither
  can return.
- License: `composer.json` says MIT, the plugin header says GPL2, and `LICENSE`
  is GPLv3. Pick one and align the metadata.
- Publishing docs: Windows is canonical and Linux is a fallback that is allowed
  to drift. Consider one document with OS sections only if publishing returns to
  Linux.
- Naming: `tests/` (development) versus runtime `test/` is a recurring source of
  mistakes. Documenting it is preferable to renaming runtime paths that URLs and
  self-tests depend on.

## Runtime diagnostics channel (wod problem file)

Idea: `webp-on-demand.php` / `webp-realizer.php` append their failures
(source rejected, config not found, sanity check tripped, etc.) to a file in
the WebP Express content dir, which the admin side examines and displays
("N conversion requests failed since the config was saved; the last one was
for /uploads/... with error X"). The wod scripts cannot bootstrap WordPress,
so a file is the only channel back to the admin side - they already report
to the visitor only through the short `X-WebP-Express-Error` header, which
the admin never sees.

Its role would be diagnostics, not recovery. Drift of the stored image
roots is detected before the first failed request by comparing the
`environment-when-config-was-saved` property in `config.json` with the
current environment (Phase 3 of
[triage/path-issues.md](triage/path-issues.md), #656). The file would show
which requests failed and how often - useful for support, and for failures
the environment comparison cannot see (permission changes, `open_basedir`
edits, security plugins blocking the scripts). Keep it size-capped and
self-pruning if ever implemented, and remember that the visitor-facing
scripts must stay fast - write-and-return, no locking.

Update (#659): a narrow variant of this idea now exists as a **recovery
flag** - when the conversion scripts' roots-based sanity checks reject,
they plant a small flag file that the next WordPress request consumes to
pull the platform-change check forward. It does not display anything; the
diagnostics display described above remains a future idea.

## Documentation

- Keep `AGENTS.md` as the routing map; grow topic docs under `docs/`.
- If the repository map outgrows `AGENTS.md`, add `docs/architecture.md`.
- If a document must always be in an agent's context, add it to the
  `instructions` array in `opencode.jsonc` (a glob is supported), or add a nested
  `AGENTS.md` near the code it covers.
- Likely first `opencode.jsonc` contents, when configured: `$schema`, an
  `instructions` glob if needed, and `permissions` rules for risky commands
  (`git push`, `composer update`, SVN operations).
