# 007 — `composer.lock` and reproducible builds

**Priority:** P2
**Status:** open
**Type:** tooling
**Opened:** 2026-12-11

## Problem

`composer.lock` is gitignored and `vendor/` is committed. Dependency versions are
therefore implicit in the committed tree, and any future CI build from floating
constraints would be non-reproducible.

## Direction

Decide whether the project stays "committed vendor" or moves to CI-built vendor.
Do not do both.

## Tasks

- [ ] Decide the long-term direction.
- [ ] If CI builds: commit `composer.lock`, build `vendor/` in CI, and stop
      committing it (a larger change).
- [ ] If committed vendor stays: document that dependency updates are explicit,
      reviewable commits, including the Composer command used.
- [ ] If CI is adopted, add an artifact manifest (source commit, lock hash).

## Notes

There is no CI today; `.github/` contains only `FUNDING.yml`.
