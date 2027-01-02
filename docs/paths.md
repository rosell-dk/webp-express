# How WebP Express handles paths

This document maps the path machinery: the deliberate decisions, where each
kind of path is computed and checked, and the known quirks. Read it before
changing anything that touches absolute paths, `DOCUMENT_ROOT`, image roots
or the sanity checks - this area is sensitive (300,000+ installs on every
combination of OS, server, multisite and symlinked or moved WordPress folders).

The plan for the open path-related issues lives in
[`triage/path-issues.md`](triage/path-issues.md).

## The kinds of paths

| Kind | What it is | Where it comes from |
| --- | --- | --- |
| **Abs path (unresolved)** | Canonicalized (dots resolved), no trailing slash, symlinks **not** resolved | `Paths::getAbsDir()` - the default everywhere |
| **Resolved path** | Symlinks expanded via `realpath()` | Only where existence/identity matters |
| **Rel-path to doc root** | Path relative to `DOCUMENT_ROOT`, no `..` allowed | `PathHelper::getRelPathFromDocRootToDirNoDirectoryTraversalAllowed()` |
| **Rel-path to image root** | Path relative to an image root id | destination calculation, `.htaccess` backreferences |
| **URL / url path** | Complete URL, or path relative to the domain | `Paths::getUrlById()` and friends |

**Root ids** (`Paths::getAbsDirById()`): `index` (= `ABSPATH`), `home`
(`get_home_path()`), `wp-content` (`WP_CONTENT_DIR`), `uploads`
(the **main** site's uploads dir - on multisite, `Paths::getUploadDirAbs()`
and `getUploadUrl()` deliberately return the main uploads dir/url in any blog
context (#612): sub-site sources then live *beneath* the uploads root and
`sites/<id>` flows through the relative path, so conversion, the `.htaccess`
rules and deletion all agree on the cache path - `sites/<id>` is part of the
cache path, never appended by `Paths::destinationRoot()`), `themes`,
`plugins`, `cache`. The "image roots" -
folders where *source* images may reside - are `uploads`, `themes`,
`plugins`, `wp-content`, `index`, searched in that order (deepest match
first: `Paths::findImageRootOfPath()`).

## Ground rules

1. **Abs paths are not realpath-resolved.** `Paths::getAbsDir()` only
   canonicalizes. Resolving loses information (you cannot go back from
   resolved to unresolved without hunting symlinks), `realpath()` fails under
   `open_basedir`, and the `.htaccess` rules must contain the server's own
   spelling of the document root to match `REQUEST_FILENAME`. History: #315
   (`dc0f2eb`), #322, `a8844fb`.

2. **Prefer WordPress-defined paths over the server's document root.**
   `DOCUMENT_ROOT` can be missing, empty, non-existing, outside
   `open_basedir`, symlinked, or carry a trailing slash (old LiteSpeed even
   dropped it entirely - see the comment in `PathHelper::isDocRootAvailable()`).
   The plugin can compute destinations from image roots alone; the document
   root is a convenience that is used only when it demonstrably works
   (`Paths::canUseDocRootForRelPaths()` and friends).

3. **Whatever concatenates `DOCUMENT_ROOT` untrails it first** -
   `rtrim($docRoot, '/')`. The one function that didn't was the #654 bug: the
   trailing slash ended up as a doubled separator in the generated
   `RewriteCond`, which never matched. The exception that proves the rule:
   `realpath()` output never has a trailing separator, so paths built from
   `realpath($_SERVER['DOCUMENT_ROOT'])` need no untrailing (except drive
   roots like `C:\`).

## The two destination structures

| | `doc-root` | `image-roots` |
| --- | --- | --- |
| Cache layout | `webp-images/doc-root/<rel from doc root>` | `webp-images/<root-id>/<rel from root>` |
| Requires | doc root available, resolvable, and all image roots beneath it | nothing beyond the image roots existing |
| `.htaccess` embeds | the `%{DOCUMENT_ROOT}` token + rel path | URL-anchored capture + token-OR-absolute `-f` checks (phase 6) |
| Fallback | auto-falls back to image-roots when the requirements fail (`canUseDocRootForStructuringCacheDir()`) | - |

This is the user-facing **"Destination structure"** option
(`lib/options/options/general/destination-structure.inc`). The option help
recommends "Image roots" in general - there are hosts that have set the
document root up incorrectly - but "Document root" on nginx, because it
requires fewer rewrite rules there. The UI only offers "Document root" when
the requirements hold; otherwise it is not selectable.

Two WP-independent implementations calculate destinations and must agree
(this duplication is a known liability): `ConvertHelperIndependent::getDestination()`
(Bulk Convert, Convert) and `Destination::getDestinationPathCorrespondingToSource()`
(File Manager). `tests/unit/DestinationConsistencyTest.php` guards their
agreement across the whole option matrix.

Image root definitions generated since #696 always carry `abs-path`, plus an
optional `rel-path` (decided per root, when it can be expressed relative to the
document root without directory traversal). `ImageRoot::getAbsPath()` is the
single resolver: it prefers `rel-path` joined to the current `DOCUMENT_ROOT`
(untrailed, including backslashes) when a rel-path exists and the document root
is available, and falls back to `abs-path` otherwise. Legacy definitions
carrying only one of the two keys remain readable; migration 20 requests
regeneration and the stored foundation keeps its historical shape until a
successful full regeneration stamps the new one.

## Fresh vs stored image roots

The image roots in the runtime-config foundation
(`webp-express-runtime-config-foundation`, since #694 and renamed in #700)
/ `wod-options.json`
are a snapshot from the last generation - but not everything in that
snapshot is equally fragile, and the storage form is chosen for resilience:

- A def carries a **rel-path whenever one can be computed for that root**
  (since #696 per root, not all-or-nothing for the set).
  `ImageRoot::getAbsPath()` joins it with the *current* `DOCUMENT_ROOT` at
  request time - so when a whole site moves and the document root follows
  it, the wod runtime self-heals along with everything else. This is the
  reason rel-paths are the primary storage form; do not "canonicalize"
  abs-paths.
- The def **always stores abs-path**, so the root remains resolvable when the
  document root becomes unavailable (the resolver falls back to it). A root
  outside the document root (e.g. the #335 shape: symlinked `wp-content` with
  a physical `WP_CONTENT_DIR`) simply has no rel-path; its abs-path is frozen
  at generation time and does drift on a move.
- Everything that bootstraps WordPress recomputes the image roots at call
  time via `Paths::getImageRootsDef()` (Convert, Bulk Convert, the File
  Manager, the log viewers) and self-heals regardless of the stored form.
  On multisite the uploads root in the def is the main uploads dir in any
  blog context (#612), so the uploads def does not vary with the blog that
  saved it - the context-dependence that used to break sub-site conversions
  is gone. (Pre-fix per-site installs can still carry site-rooted defs;
  migration 19 regenerates them.)
- The **converted file locations are move-resilient in both structures** -
  that is what the root ids are for: `webp-images/uploads/...` and
  `webp-images/themes/...` move with the site, and the doc-root structure
  mirrors the document-root rel-path likewise.
- Of the rules, the converter and the realizer rules are rel-based in both
  structures and survive a move. The **redirect-to-existing** rules survive
  it in the doc-root structure (cache check uses the `%{DOCUMENT_ROOT}`
  token), and since phase 6 (#663) also in the image-roots structure: the
  capture anchors on `%{REQUEST_URI}` + the root's URL prefix, and the
  cache `-f` check ORs a `%{DOCUMENT_ROOT}`-token arm with the absolute
  spelling (the token arm is only emitted when a rel-path from the
  document root can be calculated; without one, the absolute arm is all
  there is, as before). The **"bigger than source"** block got the same
  treatment in both structures. Worst case after a move on a setup
  without the token arm: delivery falls back to PHP serving until the
  rules are regenerated (phase 3), never to wrong files.

So a platform change spells trouble only for the pieces frozen at
generation time: abs-path-only defs, the generation-time `wod-url-path`
and `image-roots` in the runtime-config foundation (moved from
`paths-used-in-htaccess`, #665, and into the single
`webp-express-runtime-config-foundation` site option since #694 (renamed
in #700); see
[runtime-config-foundation.md](runtime-config-foundation.md)), and - on
setups where no doc-root rel-path could be calculated at generation time,
so no token arm was emitted - the image-roots redirect-to-existing and
bigger-than-source checks. Discovering that
automatically and regenerating is Phase 3 of
[triage/path-issues.md](triage/path-issues.md) (#659, done): the
conversion scripts plant a recovery flag on delivery failures, the next
page visit runs the check directly, and a daily cron baseline covers hosts
with a working spawn - the comparison is location-based and reports
human-readable root causes. The check also runs on multisite (#666):
since #612 the foundation does not vary with the blog context, and the
event it records is stored in the `webp-express-platform-change-event`
site option, because the recovered config and rules are network-wide.

**Move resilience matrix** (a site move where the document root follows
the site):

| Piece | doc-root structure | image-roots structure |
| --- | --- | --- |
| Converted file locations | mirrors the document-root rel-path | root-id folders (`webp-images/uploads/...`) |
| Stored rel-path defs | re-join with the current document root | same |
| Converter (on-demand) rules | `%{DOCUMENT_ROOT}` / rel based | rel based, no absolute paths |
| Realizer rules | rel based (`DESTINATIONREL`) | rel based (`WE_DESTINATION_REL_HTACCESS`) |
| Redirect-to-existing rules | `%{DOCUMENT_ROOT}` token | URL-anchored capture + token-OR-absolute `-f` checks (phase 6; absolute only when no doc-root rel-path could be calculated) |
| "Bigger than source" block | URL-anchored capture + token-OR-absolute dummy check (phase 6) | same |

That is only half the picture. Resilience has two axes, and the structures
win on different ones:

- **Document-root reliability** (misconfigured, `Alias`ed, symlinked, or
  changed without the site - the reality behind the #656 reports):
  **image-roots** is the resilient one. It does not depend on the document
  root at all, while the doc-root structure cannot even be used and falls
  back. This is why image-roots is the default on Apache
  (`Config.php`: `PlatformInfo::isNginx() ? 'doc-root' : 'image-roots'`).
- **Uniform site moves** (the document root follows): the **doc-root
  structure** is the resilient one, as the matrix shows. But it is not
  given that a site move takes the document root along - and when it does
  not, image-roots degrades the most gracefully, because its converter and
  realizer chains are rel based, so delivery falls back to PHP instead of
  breaking.

Neither option dominates overall - but phase 6 made the image-roots
rules themselves move-resilient (URL-anchored capture, token-OR-absolute
checks), so that structure now survives uniform moves *and* unreliable
document roots, with phase 3 regenerating whatever a change left stale
on setups where no token arm could be emitted.

When adding new consumers, prefer the fresh calculation wherever WordPress
is available; use the stored def only in the wod runtime, and pass the same
def through the whole request so the flow stays internally consistent.

## `.htaccess` generation (`HTAccessRules`)

Absolute paths appear in the image-roots rules in the `-f` existence
checks (cache dir for redirect-to-existing, dummy dir for
bigger-than-source), all passed through
`PathHelper::fixAbsPathToUseUnresolvedDocRoot()`, each OR-ed with a
`%{DOCUMENT_ROOT}`-token arm when a rel-path from the document root can
be calculated (phase 6, #663):

- the cache `-f` check for redirect-to-existing: token arm first
  (`%{DOCUMENT_ROOT}/<content-rel>/webp-images/<root-id>/%2%3.webp`),
  then the absolute spelling,
- the "bigger than source" dummy-file check: same shape, in both
  destination structures.

The source-capture regexes no longer embed absolute paths at all: they
anchor on `%{REQUEST_URI}` with the image root's URL prefix
(`/wp-content/uploads/`, or `/` for the index root), keeping the capture
group numbering (%1 prefix, %2 rel-path, %3 extension). URL space
survives moves and does not involve the document root; it also matches
on symlinked-content setups where an absolute-spelling capture could
not (#335 shape, degradation lifted in phase 6). One observed
limitation: on LiteSpeed, an early hand-prototype probe showed a spaced
file name falling back to PHP serving after a move (the final
generated-rules run served it directly) - worst case is graceful PHP
serving, never a wrong file.

That function's contract: return the path unchanged when the doc root is
unavailable/unresolvable or the path is not beneath it; otherwise substitute
the **unresolved** spelling of the document root (so symlinked doc roots keep
working in the rules). It untrails the substituted doc root at the join and
on an exact match, but never touches a filesystem root (`/`, `C:\`), which
already ends in its separator.

Note that the "bigger than source" capture is emitted in doc-root mode
too, and got the same URL anchoring. Server variables are still not
allowed inside a CondPattern regex - but the token *is* allowed in the
test-string position of an `-f` check, which is where the token arm
lives (the doc-root structure's cache check already relied on that).

Afterwards the paths are converted to forward slashes (#512) and escaped for
Apache with `escapePathForHTAccess()` (spaces, #634). Mingled mode redirects
relative to `%{REQUEST_FILENAME}` and embeds no absolute path at all.

Note that regenerating rules requires either a config change that matters to
them (`HTAccessRules::doesRewriteRulesNeedUpdate()`), the user action
"Save settings and force new .htaccess rules", a phase-3 drift recovery, or
a migration that schedules regeneration (migrations 19/20 do this for their
rule-shape changes) - a plain code fix on its own does not rewrite the
rules users already have on disk.

One thing out of our reach: in doc-root mode the rules contain the
`%{DOCUMENT_ROOT}` *token*, whose runtime value is whatever the server says.
Apache normalizes its `DocumentRoot`, so no known server feeds the token a
trailing slash; if one ever does, the right move is to prefer the
image-roots structure for it.

## Nginx

NGINX does not process `.htaccess` files, so the plugin cannot write rules
there (generating them in the UI is on the roadmap). Nginx users copy rules
from the README FAQ ("I am on NGINX or OpenResty") into their site
configuration. Two variants are published:

- the recommended **try_files** rules, which look for webps in
  `wp-content/webp-express/webp-images/doc-root/$uri.webp` - that is, they
  assume the **doc-root structure**. This is why the "Destination structure"
  option help recommends "Document root" on nginx: a single `$uri`-based
  try_files line covers every image root at once.
- alternative **rewrite** rules, which assume the **mingled** destination
  folder.

No image-roots variant has ever been published; with that structure the
rules need one try_files line per image root, which is exactly the extra
complexity the option help warns about.

Consequences for the code:

- **Both destination structures must keep working.** Nginx users'
  hand-written rules are pinned to the doc-root structure - they cannot be
  asked to migrate to image-roots just because the code would like to.
- Unlike the Apache rules (which pass relative paths or environment
  variables), the nginx rules pass **full paths** -
  `xsource=x$request_filename` / `xdestination=x$request_filename` - and the
  scripts accept those only when nginx is handling the images
  (`WodConfigLoader::isNginxHandlingImages()`). A source arriving that way is
  still gated by the image-roots membership check. A destination arriving
  that way (`WebPRealizer::getDestinationDocRoot()`) is gated by membership
  in the cache root / uploads root since the #656 re-anchoring (it was
  gated by `absPathIsInDocRoot` before - the anchor behind #614, which is
  exactly an nginx user running the README rules on a symlinked release
  directory).
- The nginx docker environment (`docker/nginx/nginx.conf`)
  mirrors the README rules and is the place to test these flows.

URL shapes on nginx: Alter HTML always produces **cache URLs** for
non-uploads images - even when the mingled option is on - because
`Paths::destinationRoot()` only takes the mingled branch for the uploads
root (uploads images get `uploads/...logo.jpg.webp`, theme images get
`wp-content/webp-express/webp-images/doc-root/wp-content/themes/.../logo.jpg.webp`).
Those cache URLs match the published realizer location and are handled by
the mingled trial failing over to the separate handler - they work
unchanged. The one URL shape the plugin never generates is the
source-spelling webp for a non-uploads image (`/wp-content/themes/.../logo.jpg.webp`);
before the #656 re-anchoring, the realizer converted those on nginx and
stored the webp in the wrong folder (#658) - now they 404, as they should.
Note that the `enable-redirection-to-webp-realizer` option (which gates
the realizer rules in the `.htaccess` and is validated by the realizer
script) is not what protects or exposes nginx: the script skips that
validation when the server software is nginx, because the nginx rules are
hand-written and cannot be gated by plugin options. On Apache/nginx
hybrids (e.g. WP Engine) the validation does apply, so the option must be
enabled there.

## Runtime entry points (`WodConfigLoader` and subclasses)

`wod/webp-on-demand.php`, `wod2/...` and the realizer do not bootstrap
WordPress. Two ways to locate everything:

- **usingDocRoot**: `DOCUMENT_ROOT` + the wp-content rel-path passed by the
  rules (env var or query string).
- **no-doc-root**: a path relative to the plugin dir (supports a symlinked
  `webp-express` plugin dir since 0.22.0).

Which mode is used was decided when the rules were written; the options are
found through the config hash passed by the rules (`wod-options.<hash>.json`,
CVE-2025-11379 hardening) or by inspecting the config dir. The file is only
generated when the standalone scripts can actually be called (either
redirection option enabled) - or kept when the .htaccess serving stack is
not positively proven by the capability probes; see
`WodOptions::isNeeded()` (#283).

## Sanity checks (`SanityCheck`)

The checks were hardened after the plugin was briefly taken down; some are
stricter than the threat model requires (see `triage/path-issues.md` for the
relaxation plan - do not just loosen them ad hoc).

Two layers:

- **Lexical** (always on, everywhere): `noNUL`, `noControlChars`,
  `noStreamWrappers`, `noDirectoryTraversal`, `absPath`. These are the actual
  security boundary and are not up for relaxation.
- **Membership**, anchored at roots since the #656 re-anchoring:
  - `absFileInOneOfTheseRoots($file, $roots)` - for files that must exist
    (the source). Used by `WebPOnDemand` and, since the re-anchoring, by the
    conversion pipeline (`ConvertHelperIndependent::convert()`,
    `findSourceMingled`, `getLogFilename()`).
  - `filePathWithinOneOfTheseRoots($path, $roots)` - for paths that need not
    exist (destinations, log dirs). Used for the conversion-time destination
    and log-dir checks and by `WebPRealizer` (destination from the rules,
    including the nginx full-path variant).
  - The roots are built with
    `ConvertHelperIndependent::buildAllowedRoots($imageRoots, $webExpressContentDirAbs)`:
    image roots for sources, cache root + uploads root for destinations,
    the content dir for log dirs. Callers that do not pass roots fall back
    to the old document-root checks (`absPathIsInDocRoot`), so the method
    signatures stay backward compatible.

`absPathIsInDocRoot` is still the right check where the **doc-root structure
itself** is involved: `findSourceSeparate`'s doc-root variant and the
structure-conditional gate in `Convert::findSource` - a
`webp-images/doc-root/...` destination cannot be mapped back to a source
without the doc root. Everywhere else it would only add failure modes on
hosts where the document root does not match the install (#344/#584/#585/#614).

The log file layout is unified on the image-roots naming for all sources
(`log/conversions/image-roots/<root-id>/<rel>.md`, #657) - it no longer
depends on the document root at all. Logs written before the unification
live under `log/conversions/doc-root/<source-rel>.md`; they are not moved,
and the File Manager log view falls back to that location when no log
exists at the unified one (`ConvertHelperIndependent::getLegacyLogFilename()`).

## Platform quirks

- **Windows**: `realpath()` returns backslash paths while WordPress path
  constants usually use forward slashes, so byte-wise prefix comparisons
  (`strpos`) silently fail - several helpers become no-ops rather than
  doing the wrong thing. The membership helpers (`isPathWithinExistingDirPath()`,
  `isFilePathWithinDirPath()`) and the boundary helper
  (`isPathBelowResolvedDir()`) therefore compare in forward-slash form, and
  the join in `fixAbsPathToUseUnresolvedDocRoot()` untrails both separators,
  so a backslash-style `DOCUMENT_ROOT` with a trailing backslash no longer
  produces a doubled separator (#557, phase 5). Pinned by
  `PathHelperDocRootTest::testWindowsBackslashDocumentRootDoesNotDoubleTheBackslash`
  and the mixed-separator tests in `PathHelperTest`.
- **Unix**: symlinks everywhere; `realpath()` fails under `open_basedir` and
  the helpers treat that as "doc root unavailable" (clean passthrough or
  fallback, never a wrong path).
- **Multisite**: `Paths::getUploadDirAbs()` and `getUploadUrl()` return the
  **main** site's uploads dir/url in any blog context (#612), so a sub-site's
  sources live beneath the uploads root and `sites/<id>` flows through the
  relative path into the cache path. `Paths::destinationRoot()` must therefore
  *not* append `sites/<id>` (#510's append was removed with the fix - it would
  double it). Legacy per-site installs may still carry stored defs and
  `.htaccess` rules rooted at `uploads/sites/<id>`; migration 19 regenerates
  the config and rules and deactivates the stale sub-site rule files.

## Known quirks - do not silently fix

Each of these is pinned by a test; change it deliberately and flip the pin.

1. ~~`fixAbsPathToUseUnresolvedDocRoot()` matches the resolved doc root with a
   plain `strpos` prefix - a sibling directory whose name merely starts with
   the doc root (`/var/www/site-extra`) gets the unresolved spelling
   substituted into it.~~ Resolved in phase 5 (#557): the match now requires
   a path-separator boundary, so sibling dirs are left unchanged. Pinned by
   `PathHelperDocRootTest::testSiblingDirectorySharingDocumentRootPrefixIsLeftUnchanged`.
2. ~~`Destination`/`ConvertHelperIndependent` test root membership with
   `strpos(...) !== false` - a substring match, not a prefix match.~~
   Resolved in phase 5 (#557): all four destination root loops (both
   `getDestination()` implementations, `BiggerThanSourceDummyFiles::pathToDummyFile()`,
   `Paths::getRootAndRelPathForDestination()`) now use the boundary-aware
   `PathHelper::isPathBelowResolvedDir()`. Pinned by
   `DestinationConsistencyTest::testSiblingDirectorySharingRootPrefixGetsNoDestination`
   and the helper tests in `PathHelperTest`.
3. The exact-match case of `fixAbsPathToUseUnresolvedDocRoot()` used to keep
   the trailing slash (fixed with #654's follow-up - see the test there for
   the history).
4. ~~The multisite destination disagreement (#612)~~ - resolved: the uploads
   root is the main site's uploads dir in any blog context, `sites/<id>` flows
   through the rel-path, and `destinationRoot()` no longer appends it. Pinned
   by `MultisiteUploadsRootTest` and the updated `DestinationConsistencyTest`
   multisite case.
5. ~~The Windows backslash join gap.~~ Resolved in phase 5 (#557):
   `untrailSlash()` strips both separators and the boundary check in
   `fixAbsPathToUseUnresolvedDocRoot()` recognises a backslash suffix, so a
   backslash `DOCUMENT_ROOT` with a trailing backslash joins with a single
   separator.

## Where the path tests live

| File | Pins |
| --- | --- |
| `tests/unit/PathHelperTest.php` | the doc-root substitution join: trailing slash, symlinked doc root, filesystem root, exact match; mixed-separator membership and `isAbsPath()` (#557); the `isPathBelowResolvedDir()` boundary helper |
| `tests/unit/PathHelperDocRootTest.php` | the environment matrix: missing/empty/unresolvable doc root, trailing/double slashes, subfolder installs, rel-path failures, `ImageRoot::getAbsPath()`, the (now fixed) sibling-prefix and Windows backslash cases |
| `tests/unit/SanityCheckTest.php` | the lexical checks + the `absPathIsInDocRoot` matrix (accepts, skips, rejects - the #344/#584/#614 behaviour) |
| `tests/unit/SanityCheckFilesInRootsTest.php` | `absFileInOneOfTheseRoots` and `filePathWithinOneOfTheseRoots`, including symlink spellings and traversal |
| `tests/unit/ConvertRootsAnchoringTest.php` | the #656 re-anchoring end to end: converting, log naming and the realizer all accept paths beneath the image roots / cache root when the document root does not match the install - and still reject paths outside them |
| `tests/unit/SymlinkedContentDirTest.php` | the #335 shape (symlinked `wp-content`, physical `WP_CONTENT_DIR`): abs-path defs, image-roots structure fallback, symlink-spelled sources accepted (the direct-delivery degradation this used to pin was lifted by phase 6's URL-anchored capture) |
| `tests/unit/HTAccessRulesTest.php` | which rules embed absolute paths (and that mingled rules embed none), escaping, the index-dir rules, the URL-anchored capture and token-OR-absolute `-f` checks (phase 6) |
| `tests/unit/DestinationConsistencyTest.php` | destination agreement across the option matrix, trailing-slash doc roots, the multisite `sites/<id>` convention, sibling-prefix rejection in all four destination root loops (#557) |
| `tests/unit/MultisiteUploadsRootTest.php` | the #612 convention: on multisite, the uploads root (def, url, destination root) is the main site's in any blog context, and sub-site conversions land at the `sites/<id>` cache path |

The symlink-dependent tests skip on Windows and run on Linux (docker or a
Linux checkout). No CI exists yet - run both platforms when touching this
area (see `docker/README.md`; the plain `php:8.3-cli` container works for the
unit suite: `docker run --rm -v <repo>:/repo -w /repo php:8.3-cli php
vendor-dev/phpunit/phpunit/phpunit --no-coverage`).
