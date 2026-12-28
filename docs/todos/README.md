# Open issues and future work

One file per issue. **This index is the priority list** — reorder the table, not
the file names. Keep closed issues as the record of why a decision was made.

This folder is for internal engineering decisions. The external GitHub issue
queue (bug reports, feature requests, support questions) is tracked separately in
[`docs/triage/`](../triage/README.md); link a GitHub issue from a todo when the
work needs a decision record.

## Conventions

- **Priority**
  - `P0` — user-facing correctness or compatibility; fix before the next release.
  - `P1` — release hygiene, metadata, documentation accuracy.
  - `P2` — developer experience, tooling, future structure.
- **Status** — `investigating` → `open` → `in progress` → `decided` / `done`.
  An issue may close as "no code change" with the decision written down.
- **Type** — `code`, `tooling`, `docs`, `investigate` (may be combined).
- Add a file, then a row here. When priorities change, reorder this table.

## Priority list

| # | Priority | Issue | Status | Type |
| --- | --- | --- | --- | --- |
| [001](001-php-56-compatibility.md) | P0 | PHP 5.6 compatibility | in progress | code, tooling |
| [002](002-release-artifact.md) | P1 | Release artifact and packaging | open | tooling, docs |
| [003](003-assets-svn-location.md) | P1 | `assets/` location in SVN | investigating | investigate |
| [004](004-version-single-source.md) | P1 | Single version source | open | tooling, docs |
| [005](005-license-metadata.md) | P1 | License metadata mismatch | open | docs |
| [006](006-publishing-docs.md) | P1 | Publishing document accuracy | open | docs |
| [007](007-composer-lock-ci.md) | P2 | `composer.lock` and reproducible builds | open | tooling |
| [008](008-opencode-config.md) | P2 | `opencode.jsonc` setup | open | config, docs |
| [009](009-test-workflow-windows.md) | P2 | Test workflow on Windows | open | investigate, docs |
| [010](010-test-vs-tests-naming.md) | P2 | `test/` vs `tests/` naming | decided | docs |
| [011](011-own-simple-html-dom.md) | P2 | Own the `simple_html_dom` dependency (#531, #630) | open | code, investigate |
| [012](012-bulk-convert-job-engine.md) | P0 | Bulk Convert job engine: pagination, resume, reconvert | decided | code |
| [013](013-config-file-debt.md) | P1 | Config file debt: changes deferred to the next forced config migration | done | code, docs |
| [014](014-config-in-database.md) | P1 | Store the main configuration in the database (site option); wod-options stays a file | in progress | code, docs |

## Template

```md
# NNN — Title

**Priority:** P?
**Status:** open
**Type:** code | tooling | docs | investigate
**Opened:** YYYY-MM-DD

## Problem

What is wrong, and how it shows up.

## Direction

The intended fix or investigation, and any decision already made.

## Tasks

- [ ] Concrete step.

## Notes

Constraints, links, and things not to do.
```
