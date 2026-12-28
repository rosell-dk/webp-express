# Old todo index (pre-#669)

Internal work is now tracked in the [GitHub issue queue](https://github.com/rosell-dk/webp-express/issues)
(labels `P0`/`P1`/`P2`). This file only maps the old `docs/todos/` numbers
(001-014, removed under #669) to their replacement issues, so references in
older comments, commits and release notes stay resolvable. The full text of
each ported todo is preserved in its issue body.

| Old todo | Title | Now |
| --- | --- | --- |
| 001 | PHP 5.6 compatibility | [#672](https://github.com/rosell-dk/webp-express/issues/672) (P0; completed parts are history in the issue) |
| 002 | Release artifact and packaging | [#673](https://github.com/rosell-dk/webp-express/issues/673) (P1) |
| 003 | `assets/` location in SVN | Resolved: SVN root `assets/` verified live and `docs/publishing-windows.md` already routes there; no issue |
| 004 | Single version source | [#674](https://github.com/rosell-dk/webp-express/issues/674) (P1) |
| 005 | License metadata mismatch | [#675](https://github.com/rosell-dk/webp-express/issues/675) (P1) |
| 006 | Publishing document accuracy | [#676](https://github.com/rosell-dk/webp-express/issues/676) (P1) |
| 007 | `composer.lock` and reproducible builds | [#677](https://github.com/rosell-dk/webp-express/issues/677) (P2) |
| 008 | `opencode.jsonc` setup | Resolved by removal: no such file in the repo; no issue |
| 009 | Test workflow on Windows | [#678](https://github.com/rosell-dk/webp-express/issues/678) (P2; setup already documented in `AGENTS.md`, clean-checkout verification remains) |
| 010 | `test/` vs `tests/` naming | Decided: do not rename (documentation-only, in `AGENTS.md`); no issue. Keep `test/` in the artifact verification list (#673) |
| 011 | Own the `simple_html_dom` dependency | [#636](https://github.com/rosell-dk/webp-express/issues/636) (pre-existing; tracks #531, #630) |
| 012 | Bulk Convert job engine | [#679](https://github.com/rosell-dk/webp-express/issues/679) (P0; decision and completed tasks preserved in the issue, remaining tasks listed there) |
| 013 | Config file debt | Done in [#665](https://github.com/rosell-dk/webp-express/issues/665) (migration 21) |
| 014 | Store main configuration in database | [#283](https://github.com/rosell-dk/webp-express/issues/283) (pre-existing; 0.26.0 done, migration 23 in 0.27.0 remains) |
