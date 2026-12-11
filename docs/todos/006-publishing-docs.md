# 006 — Publishing document accuracy

**Priority:** P1
**Status:** open
**Type:** docs
**Opened:** 2026-12-11

## Problem

`docs/publishing-windows.md` is canonical. `docs/publishing-linux.md` is a
fallback from a previous OS and is allowed to drift, as recorded in `AGENTS.md`.
The Windows document still contains commands that can mislead:

- `composer install --no-dev` followed by `composer update --no-dev` is redundant
  and unclear about which one produces the committed `vendor/`.
- `rmdir -r vendor/bin` and `rm -r` appear in a PowerShell block; PowerShell uses
  `Remove-Item -Recurse`.
- The prose mentions excluding `scripts`, but the `robocopy` command does not.
- `wrangler.jsonc` is excluded but may not exist.
- The version list is stale (see 004).

## Direction

Fix inaccuracies that can produce a wrong artifact when publishing from Windows.
Do not sync the Linux document; add a short "fallback, may be stale" banner.

## Tasks

- [ ] Make the Composer sequence unambiguous and safe for the committed vendor.
- [ ] Replace invalid PowerShell with working commands.
- [ ] Make the exclude list match the actual command.
- [ ] Add the fallback banner to the Linux document.
- [ ] Point both documents at the packaging work in 002 and 004.

## Notes

These are personal notes; optimize for correctness at publish time, not for a
general audience.
