# 011 — Own the `simple_html_dom` dependency

**Priority:** P2
**Status:** open
**Type:** code, investigate
**Opened:** 2026-12-13

## Problem

WebP Express uses `rosell-dk/dom-util-for-webp`, which parses HTML with
`kub-at/php-simple-html-dom-parser` (a namespaced wrapper around
`simple_html_dom`). That library is effectively unmaintained: the upstream
1.9.x line has not shipped a release in about seven years, and a 1.9.2 is not
expected.

Two user-visible problems follow from how the parser declares constants:

- `define()` is not namespaced, so its `HDOM_*` constants are global. When
  another plugin also bundles `simple_html_dom`, the second copy redefines them
  and PHP emits a "Constant ... already defined" notice per constant. This is
  the notice flood reported in
  [#531](https://github.com/rosell-dk/webp-express/issues/531). It is log
  pollution, not a parse failure.
- `MAX_FILE_SIZE` is global too, but defined with a `defined()` guard. If
  another plugin defined it first, WebP Express silently inherits that value
  for its Alter HTML size cutoff. A smaller value silently skips large pages;
  a larger value parses more than intended (memory/time). This is the
  order-dependent behavior described in
  [#630](https://github.com/rosell-dk/webp-express/issues/630). It emits no
  notice and is not fatal.

Neither problem can be fixed cleanly from WebP Express alone: the parser reads
`MAX_FILE_SIZE` internally, and the constants live in the vendored package.

## Direction

Take ownership of the parser dependency rather than waiting for upstream.
Options, in increasing effort:

1. **Fail safe in `dom-util-for-webp`.** Detect a pre-existing `MAX_FILE_SIZE`
   that differs from 600000 and skip Alter HTML with a clear comment instead of
   silently using a foreign threshold. Cheap, makes behavior deterministic and
   diagnosable, but does not restore Alter HTML or fix the notices.
2. **Fork or vendor a patched parser.** Replace the global `define()`s with
   namespaced constants or class constants and remove the global
   `MAX_FILE_SIZE` coupling. This fixes both #531 and #630. Keep it PHP
   5.6-compatible.
3. **Replace the parser.** Avoid `simple_html_dom` entirely, for example with a
   more careful `DOMDocument` path. Highest effort and risk of markup changes;
   only if options 1–2 prove insufficient.

Prefer option 2 if the parse surface we rely on is small enough to own, with
option 1 as an interim mitigation. Any patched copy must be shipped through
Composer, not edited inside `vendor/`.

## Tasks

- [ ] Decide between the `dom-util-for-webp` guard (1), a maintained parser
      fork (2), and replacement (3).
- [ ] If forking: identify the parser surface Alter HTML actually uses and pin
      it with tests.
- [ ] Make the constants non-global and remove the `MAX_FILE_SIZE` coupling.
- [ ] Keep PHP 5.6 compatibility for anything that ships in `vendor/`.
- [ ] Update `composer.json`/`composer.lock` and the committed `vendor/`
      through Composer, per [001](001-php-56-compatibility.md).
- [ ] Close #531 and #630 when the fix is released.

## Notes

- External tracking issue: [#636](https://github.com/rosell-dk/webp-express/issues/636);
  #531 and #630 point to it.
- `MAX_FILE_SIZE` is only a size threshold. Collisions do not cause fatals,
  data loss or security issues. The `HDOM_*` notices are the more visible
  symptom.
- `dom-util-for-webp` is also maintained by the same author, so option 2 may
  live upstream in that package rather than as a separate fork.
- Check whether `image-convert` (the webp-convert fork) shares the same
  dependency before changing package boundaries.
