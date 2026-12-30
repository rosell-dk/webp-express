# Path issues — analysis and plan

Tracking issue: **#656** — aims to clear this whole cluster.

Scope: the issues grouped under "Paths, image roots and sanity checks" in
[README.md](README.md), plus the adjacent multisite (#612) and Windows
separator (#557) reports. This is analysis and a plan, not an implementation;
the mechanics behind it are documented in [../system/paths.md](../system/paths.md).

## Background: why the checks are this strict

After the plugin was briefly taken down over a security issue, the path checks
were hardened aggressively and quickly: everything that could be anchored at
the document root was. That was the right call under time pressure - fail
closed, ship, get back on WordPress.org - but some of it goes beyond what
the threat model requires. The result is the cluster of "path is outside
document root" failures on setups where the document root is simply not a
reliable anchor (misconfigured, `Alias`ed, symlinked release dirs, moved
WordPress folders).

## The core observation

Two anchors are in use today, and the split is inconsistent:

| Flow | Check | Anchor |
| --- | --- | --- |
| `WebPOnDemand` — source image | `absFileInOneOfTheseRoots` | **image roots** ✔ |
| `WebPRealizer` (doc-root rules) — destination | `absPathIsInDocRoot` | document root |
| `Convert::findSource` + `findSourceSeparate` (doc-root structure) | `absPathIsInDocRoot` triple | document root |
| `ConvertHelperIndependent::convert()` — source, destination, log dir | `absPathIsInDocRoot` family | document root |
| `getLogFilename()` | `absPathIsInDocRoot` + doc-root layout | document root |

The on-demand flow - the one an outside visitor can reach - already anchors
at the image roots. The remaining doc-root anchors protect nothing the
image-roots checks do not already cover:

- The **source** is already guaranteed to be beneath an image root by the
  callers (`WebPOnDemand`, `Convert::convertFile` via `findImageRootOfPath`).
  The doc-root check on top only adds failure modes.
- The **destination** is always beneath the WebP Express content dir
  (`wp-content/webp-express/webp-images`, or the uploads dir when mingled).
  Membership in *those* roots is the meaningful invariant.
- The **log dir** is beneath the WebP Express content dir.

So the hypothesis holds: requiring files to reside in the document root is
not necessary. What is necessary and must stay:

- the lexical checks (NUL, control chars, stream wrappers, directory
  traversal, absolute-path shape) - the actual security boundary;
- the source being beneath an image root, the destination beneath the cache
  root (+ uploads for mingled), the log dir beneath the content dir;
- failing closed when no root matches or a root cannot be resolved
  (`open_basedir`).

One thing genuinely depends on the document root: the **doc-root destination
structure** itself - a destination like
`webp-images/doc-root/<rel-from-doc-root>` cannot be mapped back to a source
without the doc root. That dependency is fine: users whose doc root does not
cooperate already auto-fall back to the image-roots structure
(`canUseDocRootForStructuringCacheDir()`). The plan is to stop *also*
demanding the doc root everywhere else.

**Both destination structures stay supported.** This is not negotiable
within the plan: the nginx rules published in the README FAQ assume the
doc-root structure, and the "Destination structure" option help recommends
"Document root" on nginx for that reason - so there are nginx users with
hand-written rules pinned to doc-root (see the nginx section in
[../system/paths.md](../system/paths.md)). The plan re-anchors checks at image roots; it
does not deprecate the doc-root structure. #614 is precisely an nginx user
running the published rules (`xdestination=x$request_filename`) on a
symlinked release directory.

## Plan

### Phase 0 — regression safety net (done)

The behaviour is pinned by tests so that every later change is a conscious
flip, not a silent drift:

- `tests/unit/PathHelperTest.php`, `PathHelperDocRootTest.php` — the
  doc-root substitution and rel-path machinery across trailing slashes,
  symlinks, unresolvable doc roots, subfolder installs, Windows separators.
- `tests/unit/SanityCheckTest.php` — the `absPathIsInDocRoot` matrix,
  including the reject case that #344/#584 hit
  (`testAbsPathIsInDocRootRejectsPathOutsideDocumentRoot`) and the skip
  behaviours.
- `tests/unit/HTAccessRulesTest.php`, `DestinationConsistencyTest.php`,
  `SanityCheckFilesInRootsTest.php` — rule generation, destination
  agreement, the roots check, the multisite `sites/<id>` convention (#612).

### Phase 1 — anchor the conversion-time checks at image roots (done)

Landed 2026-12-21. `ConvertHelperIndependent::convert()`, `getLogFilename()`
and `serveConverted()` take an optional `$allowedRoots` argument
(`buildAllowedRoots()`); the WP-side callers pass it. `findSourceMingled()`
and `WebPRealizer::getDestinationDocRoot()` are anchored at the uploads /
cache roots unconditionally. `SanityCheck::filePathWithinOneOfTheseRoots()`
became usable for non-existing paths and roots. Callers that do not pass
roots keep the old document-root behaviour (the fallback default), and the
doc-root structure keeps its inherent document-root dependency. The log
layout decision is recorded above (#657).

Replace the doc-root membership checks that add nothing:

- `ConvertHelperIndependent::convert()`: check the source with
  `absFileInOneOfTheseRoots($source, <image roots>)` (callers pass the roots
  down; they are already loaded in every caller), the destination with
  `absFileInOneOfTheseRoots($destination, [cache root, uploads root])`, the
  log dir likewise against the content dir.
- `WebPRealizer::getDestinationDocRoot()` (query-string and nginx
  full-path variants): accept destinations beneath the cache root / uploads
  root, mirroring what `getDestinationNoDocRoot()` already does. The doc-root
  *structure* itself keeps working - nginx users' hand-written rules depend
  on it; only the check is re-anchored.
- `Convert::findSource` + `findSourceSeparate` image-roots variant: already
  anchored at the cache root - keep.
- `findSourceSeparate` doc-root variant: keep (inherent to the structure).

Decision made (2026-12-21): keep the `doc-root/` log folder for
compatibility - sources beneath the document root keep their exact current
log filenames, and the rel-path for sources outside it is derived from the
matched image root instead, under a parallel `image-roots/<root-id>/`
folder. Unifying the layout (and migrating existing log files) is deferred
to #657. (Done in #657: writes unified on the image-roots layout; existing
`doc-root/` logs stay in place and are found via a reader fallback - no
file migration.)

Outcome: #344, #584 and the #614 realizer case no longer fail; #299's
request is satisfied without a bypass constant; #585 (`Alias`) is fully
workable in image-roots mode. The caller-level tests were written red first
(`tests/unit/ConvertRootsAnchoringTest.php`), and the pinned `SanityCheckTest`
cases kept passing, as they test the method, not the callers.

### Phase 2 — verify and pin the #335 fallback (done)

Re-scoped after review (2026-12-22): the rel-path based definitions stay the
primary storage **on purpose**. `ImageRoot::getAbsPath()` joins the stored
rel-path with the *current* `DOCUMENT_ROOT` at request time, so when a whole
site moves and the document root follows it, the wod runtime self-heals along
with everything else. Making abs-path the canonical storage would freeze the
roots at save time and lose that resilience - rejected.

Verified 2026-12-22 (`tests/unit/SymlinkedContentDirTest.php`, run in
Docker/Linux): the #335 shape works end to end on current master. No
rel-path can be computed for the physical dirs, so `canUseDocRootForRelPaths()`
is false, every image-root def falls back to `abs-path`, and the structure
falls back to image-roots - also when the config still says doc-root, the
`.htaccess` generation honors it. The PHP chain accepts sources spelled
through the symlink against the physical roots (the membership checks
expand symlinks), so converting and serving on demand works.

One degradation was pinned rather than fixed: the generated rules anchored
on the physical spelling, which cannot match the symlink-spelled
`REQUEST_FILENAME` - so direct `.htaccess` delivery never fired on this
setup and every image was served by the PHP converter. Phase 6 (#663)
lifted it: the capture is now anchored on `%{REQUEST_URI}`, which matches
however the request path is spelled (the pin was flipped in
`SymlinkedContentDirTest`). #335 closed. The "symlink collector"
sketched in the comments inside
`PathHelper::getRelPathFromDocRootToDirNoDirectoryTraversalAllowed()` is
not needed. #305 (subfolder) already works - pinned by
`PathHelperDocRootTest::testRelPathToSubfolderInstallIncludesTheSubfolder`.

### Phase 3 — recover when the platform configuration changes (image-root drift) (done)

Tracking issue: **#659** (objective + technical analysis).

The image roots in `config.json` / `wod-options.json` are a snapshot from the
last settings save - and so are the `.htaccess` rules. The two consumers
behave differently after a platform change (site moved, `wp-content`
relocated, uploads dir reconfigured, document root changed):

- Everything that bootstraps WordPress recomputes the image roots at call
  time (`Paths::getImageRootsDef()`) and self-heals.
- The wod runtime (`webp-on-demand`, `webp-realizer`) deliberately does not
  bootstrap WordPress, and works from the stored snapshot - coherent as long
  as the rules were written at the same time. After a change the snapshot has
  drifted and that pipeline fails ("not inside any of the allowed roots")
  without telling the admin what to do.

Nothing detects the drift today - but the pieces of a detector are already
there. `config.json` carries an `environment-when-config-was-saved` property
with the `image-roots` def, the document-root availability flags and the
`document-root` spelling at save time (written in `lib/options/submit.php`) -
nothing reads it yet. And the sibling snapshot at the config root,
`paths-used-in-htaccess` (currently only `wod-url-path`), is already compared
against fresh values by the "Wordpress paths have changed" warning on the
options page (`lib/options/page-messages.php`). Both are save-time
snapshots; the drift display already exists and only needs widening.

The requirements for this phase: discovery must be **automatic** (a
periodic cron check - not something the admin triggers by visiting the
options page), and recovery must **regenerate the config and the .htaccess
files** - a warning alone is not enough. The work:

1. Detect it automatically: a recurring WP-Cron event (daily) compares the two
   save-time snapshots - `environment-when-config-was-saved` and
   `paths-used-in-htaccess` - against the current environment (the freshly
   computed `Paths::getImageRootsDef()`, the doc-root flags,
   `$_SERVER['DOCUMENT_ROOT']`, `Paths::getWodUrlPath()`), and stores the
   result in an option so the options page can display the details.
   Discovery must not rely on admin logins: scheduling happens lazily on
   every WordPress request (hooked to `init`). On low-admin sites the
   conversion scripts plant a recovery flag when a delivery request fails -
   *any* failure, because the drift-shaped ones cannot be enumerated
   reliably (the "document root is no longer available" failure, for
   example, is a plain exception thrown before the config is even located -
   found by testing exactly that scenario). The flag lives in the WebP
   Express content dir (wp-content/webp-express) - never inside the plugin
   dir, where security plugins would flag an unexpected file in their
   integrity checks. When the failure happened before the content dir was
   located (for example when the document root itself became unavailable),
   it is found by inspection instead
   (`PathHelper::guessWebPExpressContentDir()`: the plugin dir is
   [wp-content]/plugins/webp-express, and the content dir is only returned
   when a "webp-express" folder verifiably exists two levels up) - and when
   even that cannot safely establish it, no file is written anywhere: the
   daily check covers the recovery (a moved plugin dir must never result in
   writes to a folder that should not be written to). The flag is only
   written when
   missing, so request storms cannot cause write storms. The next *page
   visit* consumes the flag and runs the check **directly** - deliberately
   not via a scheduled cron event, because WP-Cron's visit-triggered spawn
   is a non-blocking loopback request that fails silently on many hosts
   (observed: an event sat "now"/due in the list for ten minutes without a
   single page visit firing it - and a scheduled pull-forward is also
   silently dropped by `wp_schedule_single_event()`'s ten-minute duplicate
   rule when the daily event is due). The check itself decides whether
   anything is actually wrong, so a flag planted by a crafted request - or
   by a non-drift failure - is harmless: it costs one cheap comparison,
   and a real recovery costs the unlucky visitor a few seconds, once.
   The daily recurring event stays as the baseline for hosts where the
   spawn works; when it is more than an hour overdue (the spawn is broken),
   the check runs on the request instead and is rescheduled, so the daily
   cadence is kept everywhere.
   Caveat: on hosts without a real system cron, WP-Cron fires on page
   visits - acceptable, since it does not require *admin* visits; the check
   is cheap and idempotent. (A site with no traffic of any kind does not
   run PHP at all - nothing can recover it from the inside.)
   The comparison is **structure-aware** about what actually breaks.
   A uniform site move (the document root follows the site) leaves the
   doc-root structure serving: the rel-path defs re-join with the new
   document root, and the redirect-to-existing rules use the
   `%{DOCUMENT_ROOT}` token - only the "bigger than source" regexes go
   stale (they anchor on the absolute image-root path in *both*
   structures; Apache forbids server variables in a CondPattern). The
   image-roots structure additionally breaks its redirect-to-existing
   rules, which must anchor on the absolute image-root and cache-dir
   spellings. Both cases warrant regeneration; the notice urgency can
   differ.
   Note: the `document-root` entry is currently written to the wrong place
   (`$config['document-root']` instead of
   `$config['environment-when-config-was-saved']['document-root']`), and
   `paths-used-in-htaccess` sits at the config root as well. Both
   placements are deferred to the next forced config migration
   [#665](https://github.com/rosell-dk/webp-express/issues/665) - until then the drift
   check must read both placements tolerantly. (Executed in migration 21,
#665: the values are moved into the group, writes use only the new
placement, and the readers keep tolerating the legacy one.)
2. Recover by regenerating, not by nagging: on a mismatch, run the same
   code path as a settings save with forced rules
   (`Config::saveConfigurationAndHTAccess()`), so that `config.json`,
   `wod-options` and the `.htaccess` files are regenerated together and
   stay internally consistent. When the recovery changes the structure
   choice (the document root stopped cooperating, so the destination
   structure falls back to image-roots), the config's structure value is
   persisted (one-directional: doc-root -> image-roots; going back is an
   admin decision) and the converted files are moved with `CacheMover` -
   which locates the old doc-root cache folders through the save-time
   rel-paths in the stored environment, because the current document
   root cannot be used for that anymore. Guardrails: if the fresh
   environment is unhealthy or a write fails, keep the existing config
   and rules untouched and fall back to notifying; record the event in an
   option and show it as a **global dismissable message**
   (`DismissableGlobalMessages` - visible on all admin pages, re-queued
   after a dismissal for a later event) - on success as well as on
   failure, with a button that goes to the settings in the failure case.
   The change list is curated for humans: the three doc-root flags
   collapse into one phrase, and consequences are not reported as changes
   of their own - when the availability flip changes the storage form of
   the image-root definitions, the *locations* are compared (resolving the
   rel-path spelling against the document root that was current at the
   time), so only the root cause is listed, and the structure flip is
   reported as part of the recovery sentence, not as a bullet.
   Decision point: whether auto-regeneration should be possible to
   disable (default: on).
3. Complementary: feed the image-roots def into `paths-used-in-htaccess`,
   so that a re-save also regenerates rules whose stored paths have become
   outdated - also when the save happens for unrelated reasons. Beware:
   `arePathsUsedInHTAccessOutdated2()` and the warning loop in
   `page-messages.php` only compare properties that exist in the *old*
   config, so a newly added property is never detected as missing - extend
   both to treat a missing property as outdated, the way
   `doesRewriteRulesNeedUpdate()` already does for its properties.
4. Better failure guidance on the wod side: when the stored roots reject a
   source/destination, point at the recovery (re-save options, force new
   rules) - `ImageRoot::getAbsPath()` already carries that message for the
   unresolvable-rel-path case; extend it to the membership rejections. Keep
   the visitor-facing `X-WebP-Express-Error` header short and log the
   guidance. This matters most for the case where item 2 failed to
   regenerate.
5. Version-driven changes to the def layout (a release changing how image
   roots are stored) go through the existing migration system, which can
   then trigger 1-2.

A related idea - letting the wod scripts write their failures to a file that
the admin side examines and displays - is recorded in `docs/future.md` as a
future diagnostics channel. It is deliberately out of scope here: the
environment comparison detects drift before the first failed request; the
file would only show *which* requests failed and how often, which is
diagnostics rather than recovery.

No report covers this yet - it is preventive, noted while reviewing the
Phase 1 work. Tracked here under #656.

### Phase 4 — reconcile the multisite destination convention (done; #612)

Landed 2026-12-28. The fix follows the settled convention above: on
multisite, `Paths::getUploadDirAbs()` / `getUploadUrl()` now return the
**main** site's uploads dir/url in any blog context (via a cached
`switch_to_blog(main)` + `wp_upload_dir(null, false)`), so sub-site sources
live beneath the uploads root and `sites/<id>` flows through the rel-path.
`Paths::destinationRoot()`'s old #510 `sites/<id>` append was removed - with
the main-rooted root it would have doubled the segment. No consumer needed
changes beyond that: the fresh def, the rules (anchored on the uploads
root), the upload/delete hooks, Bulk Convert and Alter HTML all derive from
`getAbsDirById('uploads')` / `getUploadUrl()`. The mechanism made the
"per-site .htaccess bake-in" sketched below unnecessary: the per-site
`.htaccess` stops being per-site (it is written to the main uploads dir
from any context). Red-first: `tests/unit/MultisiteUploadsRootTest.php`
(separate-process multisite stubs) plus the flipped pin in
`DestinationConsistencyTest`. Legacy per-site installs are covered by
migration 19 (bumped in `AdminInit`): on multisite it deactivates the
plugin's rules in every `uploads/sites/<id>/.htaccess` that carries our
marker (they would shadow the main uploads rules - cf. #478) and schedules
a config + rules regeneration (the migrate14-16 cron pattern), which
refreshes the stored defs to the main-rooted form. Verified 2026-12-28:
**all eight multisite docker scenarios pass 11/11** (pre-fix the
image-roots ones failed 6/11 or 7/11; the doc-root ones stay green), and
the unit suite is green on Windows and Linux with the PHP 5.6 scan clean.
#612 closed with the fix.

Analysis posted on #612 (2026-12-23). The root cause: the uploads image root
is the only context-dependent image root - `wp_upload_dir()` includes
`sites/<id>` for the current blog - and its consumers either freeze it at
save time (rules, wod def) or recompute it fresh in the current blog
(upload/delete hooks, Bulk, result URLs, purge). Consequences: in
network-activated + image-roots mode, sub-site conversions land at a path
nobody delivers from (dead duplicates, every first delivery via PHP) and
deletions miss the delivered files (orphans - the original report); in
per-site activation, all sub-sites share `webp-images/uploads/<rel>` and
same-named uploads overwrite each other across sites. The doc-root
structure and mingled are immune (no `wp_upload_dir` involved).

The convention is settled: **the cache path must contain `sites/<id>` for
sub-sites**. The mechanism: on multisite, the uploads image root is always
the *main* uploads dir, so `sites/<id>` flows through the relative path -
which makes `destinationRoot`'s #510 append agree by construction, and
leaves the network-mode rules and stored def correct as they are. The
remaining work: make `getImageRootsDef()` (and the fresh consumers) use
the main uploads root on multisite; bake `sites/<id>` into the per-site
`.htaccess` cache-check when its anchor dir is a sub-site uploads dir;
align the deletion hook, Bulk and purge paths; update the
`DestinationConsistencyTest` multisite pin.

Before any of that: build the multisite test environments. Done and
live-validated (2026-12-23, #660): the eight scenario folders
`docker/multisite-{subdir,subdomain}-{network,persite}-{imageroots,docroot}`
(ports 8090-8097, all sharing `docker/multisite-shared/`). Four scenario
shapes booted end to end: the doc-root one passes all 11 verify checks
(validating the immunity analysis), the image-roots ones fail exactly the
checks that reproduce the four consequence cases - the phase 4 definition
of done is: those checks turn green without breaking the doc-root 11. A
small hardening candidate surfaced while booting: `HTAccess::saveRules`
could create the cache dir before writing its rules (a first save via
CLI/API otherwise silently drops them; the browser flow is unaffected
because the options page creates the dir first).

### Phase 5 — Windows and prefix-matching polish (done; #557)

Landed 2026-12-28. Analysis posted on #557. What changed:

- `fixAbsPathToUseUnresolvedDocRoot()` learned about backslashes: the join
  untrails both separators (`untrailSlash()` strips `/` and `\`) and the
  suffix-boundary check recognises a `\` suffix - a Windows document root
  ending in a backslash no longer produces a doubled separator in the
  generated rules. The flipped pin:
  `testWindowsBackslashDocumentRootDoesNotDoubleTheBackslash`.
- The sibling-dir quirk is fixed in the same function: the prefix match now
  requires a path-separator boundary (empty suffix, suffix starting with
  `/` or `\`, or a resolved root that itself ends with a separator), so a
  directory merely starting with the resolved document root is left
  unchanged. Flipped pin:
  `testSiblingDirectorySharingDocumentRootPrefixIsLeftUnchanged`.
- The four destination root loops (`Destination`, `ConvertHelperIndependent`,
  `BiggerThanSourceDummyFiles::pathToDummyFile()`,
  `Paths::getRootAndRelPathForDestination()`) test membership with the new
  boundary-aware `PathHelper::isPathBelowResolvedDir()` instead of
  `strpos(...) !== false`. Pinned by
  `testSiblingDirectorySharingRootPrefixGetsNoDestination` (pre-fix, the
  sibling source produced a corrupted `.../uploads/private/photo.jpg.webp`).
- #557 proper: `isPathWithinExistingDirPath()` and
  `isFilePathWithinDirPath()` now compare in forward-slash form, so mixed
  separators (backslash `realpath()` output next to forward-slash WP
  constants - the reporter's XAMPP shape) match. `isAbsPath()` recognises
  Windows absolute paths. Pinned by the mixed-separator tests in
  `PathHelperTest` (string logic, runs on any OS).

Verified 2026-12-28: unit suite green on Windows and Linux (422 tests),
PHP 5.6 scan clean, and the imageroots + docroot docker scenarios still
pass 11/11 end to end. #557 closed with the fix.

The three bullets as originally planned:

- Teach the `fixAbsPathToUseUnresolvedDocRoot()` join about
  `DIRECTORY_SEPARATOR` (the pinned Windows backslash gap).
- Replace the naive prefix/substring matches (the sibling-dir quirk in
  `fixAbsPathToUseUnresolvedDocRoot()`, the `strpos(...) !== false` in the
  destination root loop) with path-boundary comparisons.
- #557 (Windows separators) gets a proper review alongside.

Low priority: these do not correspond to open reports (except #557) and the
quirks are pinned.

### Phase 6 — move-resilient image-roots rules (done; #663)

Landed 2026-12-28. The design from the sketch below was prototyped by
hand in the Apache and LiteSpeed docker environments (including a
simulated site move: docroot path change via symlink + server config),
then implemented in `HTAccessRules`:

- Source capture anchored on `%{REQUEST_URI}` with the image root's URL
  prefix (`HTAccessRules::getImageRootUrlPrefixPattern()`) instead of the
  absolute filesystem spelling - in redirect-to-existing (image-roots)
  and in the bigger-than-source block (both structures). Capture group
  numbering unchanged (%1/%2/%3).
- Cache and dummy `-f` checks gained a `%{DOCUMENT_ROOT}`-token arm
  OR-ed before the absolute spelling (`HTAccessRules::fileExistsCond()`),
  emitted only when a rel-path from the document root can be calculated.
  The long-disabled `replaceDocRootWithApacheTokenIfDocRootAvailable()`
  TODO is removed - superseded by this.
- Migration 20 regenerates config + rules once on update (scheduled cron
  event, the migrate14-19 pattern), so existing installs gain the new
  rule shape without a manual force-save.

Verified live on both servers with the *generated* rules: direct
delivery before and after a simulated move (Apache and LiteSpeed),
spaced and uppercase file names, bigger-than-source dummy bypass,
on-demand conversion untouched, multisite imageroots scenario still
11/11 (the unanchored URL-prefix regex matches `/site2/wp-content/...`
as designed). One anomaly noted: an early hand-prototype probe showed a
spaced name falling back to PHP serving on LiteSpeed after a move; the
final generated-rules run served it directly - worst case remains
graceful PHP serving. Unit suite green on Windows and Linux, PHP 5.6
scan clean. #663 closed with the fix.

First sub-step (2026-12-28): the `docker/litespeed` environment exists
(built for this phase - LiteSpeed's rewrite engine is the second
`.htaccess` implementation whose behaviour the redesigned rules must
survive). It runs LiteSpeed Web Server 6.3.7 Enterprise (trial key,
auto-downloaded on first start) with LiteSpeed PHP 8.3 on port 8083;
docroot `/var/www/vhosts/localhost/html`, PHP as uid 1000. Baseline
proven live: the current image-roots rules work under LiteSpeed -
direct delivery (`X-WebP-Express: Redirected directly to existing webp`)
and on-demand conversion both work, no rewrite errors in its log. (The
`docker/dev` environment was renamed to `docker/apache` alongside, keeping
its compose project name.)

All three abs-anchored spots in image-roots mode have a plausible
non-absolute design, which would make that structure resilient on both
axes of the resilience matrix at once ([../system/paths.md](../system/paths.md)):

- The **source-capture regex** could anchor on `%{REQUEST_URI}` with the
  image root's URL prefix instead of on the absolute filesystem spelling
  (`RewriteCond %{REQUEST_URI} (?i)(/wp-content/uploads/)(.*)(\.jpe?g|\.png)$`).
  URL space survives moves and does not involve the document root at all.
  (The mingled rules show that prefix-free capture works in per-dir
  context; here the URL prefix replaces the abs prefix as the anchor that
  separates the root from the within-root rel-path.)
- The **cache and bigger-than-source `-f` checks** could use the
  `%{DOCUMENT_ROOT}` token - allowed in the test-string position, the way
  the doc-root structure already does - OR-ed with the absolute spelling:
  `RewriteCond %{DOCUMENT_ROOT}/<content-rel>/webp-images/<root-id>/%2%3.webp -f [OR]`
  `RewriteCond <abs-content>/webp-images/<root-id>/%2%3.webp -f`.
  The token arm survives moves that take the document root along; the
  absolute arm keeps working when the document root is unreliable, because
  it was written from the WordPress paths, not from the document root.
  Together they cover both axes, at the cost of longer rules.

The disabled `replaceDocRootWithApacheTokenIfDocRootAvailable()` TODO in
`HTAccessRules` showed the token direction was considered before; it was
tested live on Apache and LiteSpeed (see the landing note at the top of
this section) and adopted. Phase 3 remains valuable (it regenerates
everything else a platform change can stale - abs-path-only defs on the
#335 shape, `paths-used-in-htaccess`, setups where no token arm could be
emitted), but a uniform move no longer breaks direct delivery on its own.

## Issue disposition

| Issue | Phase | Note |
| --- | --- | --- |
| #344 destination outside doc root | 1 (closed) | the pinned reject case |
| #584 doc root does not match install | 1 (closed) | same failure, reported twice |
| #614 symlinked release dir (realizer) | 1 (closed) | nginx + published README rules; realizer anchors at cache root |
| #299 bypass request | 1 (closed) | satisfied by relaxation, no constant needed |
| #585 Apache `Alias` | 1 (closed) | works in image-roots mode |
| #305 WP in subfolder | none (closed) | already worked, pinned by test |
| #658 realizer converted non-uploads webp URLs in place | 1 (closed) | nginx edge case, URLs the plugin never produces; found in review, pinned by ConvertRootsAnchoringTest |
| #335 symlinked wp-content, physical path | 2 (closed) | the abs-path fallback works; verified and pinned; the direct-delivery degradation was lifted in phase 6 (#663) |
| image-root drift after platform change | 3 (#659, closed) | detection on any page visit + automatic regeneration; live-tested |
| move-resilient image-roots rules | 6 (#663, closed) | REQUEST_URI capture + token-OR-abs `-f` checks, prototyped and verified live on Apache + LiteSpeed incl. simulated moves; migration 20 rolls the new rule shape out |
| #612 multisite destination | 4 (closed) | convention settled and implemented: sites/&lt;id&gt; in cache path via main-uploads root; `destinationRoot` append removed; migration 19 regenerates legacy per-site configs/rules and deactivates stale sub-site `.htaccess` rules; all eight docker scenarios 11/11 |
| #557 Windows separators | 5 (closed) | separator-blind membership checks fixed (mixed backslash/forward-slash paths now match); prefix matches now require a separator boundary (doc-root substitution + all four destination root loops); Windows backslash join fixed |

## Verification strategy

- Unit suite on Windows **and** Linux (symlink tests only run on Linux; the
  plain `php:8.3-cli` container is enough - see `docs/system/paths.md`).
- The docker Apache dev environment for live rule generation; the nginx
  environment for the realizer flows. A trailing-slash `DocumentRoot` can be
  set in the container's httpd config to reproduce #654's server shape.
- The runtime self-tests and `?debug` links (fixtures in `test/`) on a site
  with a symlinked document root before closing #614.
- Each phase lands separately with its tests flipped in the same commit, so
  a bisect is meaningful.

When a phase closes its issues, remove their rows from the P1 list in
[README.md](README.md) and credit the reporters in
`docs/release-notes.md` + `README.txt` as usual.
