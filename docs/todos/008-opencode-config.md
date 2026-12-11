# 008 — `opencode.jsonc` setup

**Priority:** P2
**Status:** open
**Type:** config, docs
**Opened:** 2026-12-11

## Problem

`opencode.jsonc` exists at the repository root but is empty and untracked. An
empty config is confusing, and it is now another manual publish exclusion.

## Direction

Either configure it minimally or remove it. If kept, commit it so every
contributor gets the same behavior.

## Tasks

- [ ] Add `$schema` and any needed `instructions` globs.
- [ ] Consider `permissions` rules for risky commands (`git push`,
      `composer update`, SVN operations).
- [ ] Decide tracked versus gitignored.
- [ ] Add it to the release exclusion list (002) if tracked.

## Notes

Personal model and theme choices belong in the global config, not in this
repository.
