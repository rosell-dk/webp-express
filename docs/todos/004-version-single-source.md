# 004 — Single version source

**Priority:** P1
**Status:** open
**Type:** tooling, docs
**Opened:** 2026-12-11

## Problem

The plugin version is duplicated:

- `webp-express.php` header `Version:` (source of truth)
- `README.txt` `Stable tag`
- `lib/classes/ConvertHelperIndependent.php` (user-agent string)

The publishing checklist also says to update `lib/options/enqueue_scripts.php`,
but that file uses `$ver = '3'` as a cache-buster, not the plugin version.

## Direction

Keep the plugin header authoritative. Add a bump script for the known locations,
and have packaging read the header instead of duplicating the version.

## Tasks

- [ ] Add a `bump-version` script (PHP or Node) that updates the three real
      locations and validates the result.
- [ ] Fix the stale `enqueue_scripts.php` item in the publishing documents.
- [ ] Have the packaging script (002) read `Version:` from the header.

## Notes

`README.txt` also contains version numbers in changelog headings. The script
should update only `Stable tag`, not rewrite history.
