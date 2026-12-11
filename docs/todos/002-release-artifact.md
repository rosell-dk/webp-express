# 002 — Release artifact and packaging

**Priority:** P1
**Status:** open
**Type:** tooling, docs
**Opened:** 2026-12-11

## Problem

The repository is also the installable plugin, so publishing copies the working
tree. What ships is defined by two checklists that have diverged:

- `docs/publishing-windows.md` removes `tests/`, `phpunit.xml.dist` and
  `opencode.jsonc`, and excludes `.git*`, `.github/`, `composer.lock`.
- `docs/publishing-linux.md` excludes fewer paths and would ship `tests/`,
  `phpunit.xml.dist`, `docs/` and `opencode.jsonc`.

Both ship `docs/`. Vendor pruning is a hand-maintained list. Every new dev file
needs another manual exception. See `docs/future.md` for the design rationale.

## Direction

Keep one repository and the no-build-step property. Add an explicit release
boundary: start with **C** (`.gitattributes export-ignore`), then **A** (a
packaging script); **B** (`.distignore` + `wp dist-archive`) only if WP-CLI is
adopted.

## Tasks

- [ ] Add `.gitattributes` with `export-ignore` for dev-only paths; keep `test/`.
- [ ] Write the cross-platform packaging script (or adopt B).
- [ ] Verify the artifact: `test/` and `vendor/autoload.php` present; `tests/`,
      `docs/`, `.git*`, `opencode.jsonc`, `composer.lock`, `phpunit.xml.dist`
      absent.
- [ ] Replace the per-OS copy steps with the single build command.
- [ ] Decide whether `composer.json` and `README.md` ship.
- [ ] Route `assets/` correctly (see 003).

## Notes

Package from the committed `vendor/`; do not run Composer during packaging, so a
publish cannot half-mutate the working tree. Version bumping stays separate (004).
