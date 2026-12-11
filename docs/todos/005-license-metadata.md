# 005 — License metadata mismatch

**Priority:** P1
**Status:** open
**Type:** docs
**Opened:** 2026-12-11

## Problem

Three different license claims:

- `composer.json`: MIT
- `webp-express.php` header: `License: GPL2`
- `LICENSE`: GPLv3

## Direction

Decide the intended license first; this is a legal/metadata decision, not a
mechanical edit. WordPress.org plugins are expected to be GPLv2-compatible. Then
align every place that states it.

## Tasks

- [ ] Decide the intended license and whether "or later" applies.
- [ ] Align `composer.json`, the plugin header, `LICENSE` and the readmes.
- [ ] Check that `vendor/` package licenses remain compatible.

## Notes

Do not change the license text as part of an unrelated cleanup.
