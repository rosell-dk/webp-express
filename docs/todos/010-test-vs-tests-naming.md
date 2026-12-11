# 010 — `test/` vs `tests/` naming

**Priority:** P2
**Status:** decided
**Type:** docs
**Opened:** 2026-12-11

## Problem

`test/` ships and is used at runtime (image fixtures). `tests/` is the
development suite. The near-identical names cause mistakes and make release
exclude lists risky.

## Decision

Do not rename. Runtime URLs, `.htaccess` debug links, `SelfTestHelper`,
`TestRun` and `KeepEwwwSubscriptionAlive` depend on the `test/` paths.
Documenting the distinction is safer than moving runtime files.

This is intentionally a **documentation-only** resolution, with no code change.

## Tasks

- [x] Document the distinction in `AGENTS.md`.
- [ ] Keep `test/` in the artifact verification list (002).

## Notes

If the names are ever revisited, treat it as a migration with URL and self-test
compatibility checks, not a cleanup.
