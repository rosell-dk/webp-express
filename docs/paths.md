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
(`wp_upload_dir()['basedir']` - note: on a multisite subsite this already
ends with `sites/<id>`), `themes`, `plugins`, `cache`. The "image roots" -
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
| `.htaccess` embeds | the `%{DOCUMENT_ROOT}` token + rel path | absolute paths (unresolved doc-root spelling) |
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

Image root definitions in the config carry `rel-path` when the doc root is
usable and `abs-path` otherwise; `ImageRoot::getAbsPath()` re-joins
`DOCUMENT_ROOT` (untrailed) with the rel-path at runtime.

## Fresh vs stored image roots

The image roots in `config.json` / `wod-options.json` are a **snapshot** from
the last settings save - and so are the `.htaccess` rules and the
`paths-used-in-htaccess` comparison data. Two kinds of consumers:

- Everything that bootstraps WordPress recomputes the image roots at call
  time via `Paths::getImageRootsDef()` (Convert, Bulk Convert, the File
  Manager, the log viewers). After a platform change - site moved,
  `wp-content` relocated, uploads dir reconfigured - these paths self-heal
  on the next request.
- The wod runtime (`webp-on-demand.php`, `webp-realizer.php`) deliberately
  does not bootstrap WordPress (performance), and works from the stored
  snapshot - coherent, because the rules feeding it were written at the same
  time. After a platform change the snapshot has drifted and that pipeline
  fails ("not inside any of the allowed roots") without telling the admin
  what to do. Recovery today: re-save options and force new rules. Detecting
  the drift and improving the recovery guidance is Phase 3 of
  [triage/path-issues.md](triage/path-issues.md).

When adding new consumers, prefer the fresh calculation wherever WordPress is
available; use the stored def only in the wod runtime, and pass the same def
through the whole request so the flow stays internally consistent.

## `.htaccess` generation (`HTAccessRules`)

In image-roots mode, absolute paths appear in exactly three places, all
passed through `PathHelper::fixAbsPathToUseUnresolvedDocRoot()`:

- the `RewriteCond %{REQUEST_FILENAME} (?i)(<dir>/)...` regex that captures
  the source's rel-path,
- the `RewriteCond <cache-dir>/%2%3.webp -f` existence check,
- the "bigger than source" dummy-file check.

That function's contract: return the path unchanged when the doc root is
unavailable/unresolvable or the path is not beneath it; otherwise substitute
the **unresolved** spelling of the document root (so symlinked doc roots keep
working in the rules). It untrails the substituted doc root at the join and
on an exact match, but never touches a filesystem root (`/`, `C:\`), which
already ends in its separator.

Afterwards the paths are converted to forward slashes (#512) and escaped for
Apache with `escapePathForHTAccess()` (spaces, #634). Mingled mode redirects
relative to `%{REQUEST_FILENAME}` and embeds no absolute path at all.

Note that regenerating rules requires either a config change that matters to
them (`HTAccessRules::doesRewriteRulesNeedUpdate()`) or the user action
"Save settings and force new .htaccess rules" - shipping a code fix does not
rewrite the rules users already have on disk.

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
  that way (`WebPRealizer::getDestinationDocRoot()`) is gated by
  `absPathIsInDocRoot` - the anchor behind #614, which is exactly an nginx
  user running the README rules on a symlinked release directory.
- The nginx docker environment (`docker/nginx-fpm-php8.3-dev/nginx.conf`)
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
CVE-2025-11379 hardening) or by inspecting the config dir.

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

The log file layout still mirrors the doc-root structure for sources beneath
the document root (`log/conversions/doc-root/<source-rel>.md`, unchanged for
compatibility); sources outside it are named after their image root
(`log/conversions/image-roots/<root-id>/<rel>.md`). Unifying the layouts is
tracked in #657.

## Platform quirks

- **Windows**: `realpath()` returns backslash paths while WordPress path
  constants usually use forward slashes, so byte-wise prefix comparisons
  (`strpos`) silently fail - several helpers become no-ops rather than
  doing the wrong thing. One real gap remains: the join in
  `fixAbsPathToUseUnresolvedDocRoot()` untrails forward slashes only, so a
  backslash-style `DOCUMENT_ROOT` with a trailing backslash still produces a
  doubled separator. Pinned by
  `PathHelperDocRootTest::testWindowsBackslashDocumentRootStillDoublesTheBackslash`
  - flip that test when fixing.
- **Unix**: symlinks everywhere; `realpath()` fails under `open_basedir` and
  the helpers treat that as "doc root unavailable" (clean passthrough or
  fallback, never a wrong path).
- **Multisite**: the subsite uploads root contains `sites/<id>`.
  `ConvertHelperIndependent::getDestination()` mirrors relative to that root,
  so `sites/<id>` is *not* in the cache path - while
  `Paths::destinationRoot()` *appends* `sites/<id>` (#510). The two disagree;
  that is #612, pinned by
  `DestinationConsistencyTest::testSubsiteUploadsRootStripsSitesSegmentFromDestination`.

## Known quirks - do not silently fix

Each of these is pinned by a test; change it deliberately and flip the pin.

1. `fixAbsPathToUseUnresolvedDocRoot()` matches the resolved doc root with a
   plain `strpos` prefix - a sibling directory whose name merely starts with
   the doc root (`/var/www/site-extra`) gets the unresolved spelling
   substituted into it. Callers only pass image-root dirs, so it does not
   bite in practice.
   (`PathHelperDocRootTest::testNaivePrefixMatchAlsoSubstitutesIntoSiblingDirectory`)
2. `Destination`/`ConvertHelperIndependent` test root membership with
   `strpos(...) !== false` - a substring match, not a prefix match.
3. The exact-match case of `fixAbsPathToUseUnresolvedDocRoot()` used to keep
   the trailing slash (fixed with #654's follow-up - see the test there for
   the history).
4. The multisite destination disagreement (#612, pinned as above).
5. The Windows backslash join gap (pinned as above).

## Where the path tests live

| File | Pins |
| --- | --- |
| `tests/unit/PathHelperTest.php` | the doc-root substitution join: trailing slash, symlinked doc root, filesystem root, exact match |
| `tests/unit/PathHelperDocRootTest.php` | the environment matrix: missing/empty/unresolvable doc root, trailing/double slashes, subfolder installs, rel-path failures, `ImageRoot::getAbsPath()`, the sibling-prefix and Windows quirks |
| `tests/unit/SanityCheckTest.php` | the lexical checks + the `absPathIsInDocRoot` matrix (accepts, skips, rejects - the #344/#584/#614 behaviour) |
| `tests/unit/SanityCheckFilesInRootsTest.php` | `absFileInOneOfTheseRoots` and `filePathWithinOneOfTheseRoots`, including symlink spellings and traversal |
| `tests/unit/ConvertRootsAnchoringTest.php` | the #656 re-anchoring end to end: converting, log naming and the realizer all accept paths beneath the image roots / cache root when the document root does not match the install - and still reject paths outside them |
| `tests/unit/HTAccessRulesTest.php` | which rules embed absolute paths (and that mingled rules embed none), escaping, the index-dir rules |
| `tests/unit/DestinationConsistencyTest.php` | destination agreement across the option matrix, trailing-slash doc roots, the multisite `sites/<id>` convention |

The symlink-dependent tests skip on Windows and run on Linux (docker or a
Linux checkout). No CI exists yet - run both platforms when touching this
area (see `docker/README.md`; the plain `php:8.3-cli` container works for the
unit suite: `docker run --rm -v <repo>:/repo -w /repo php:8.3-cli php
vendor-dev/phpunit/phpunit/phpunit --no-coverage`).
