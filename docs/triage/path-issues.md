# Path issues — analysis and plan

Tracking issue: **#656** — aims to clear this whole cluster.

Scope: the issues grouped under "Paths, image roots and sanity checks" in
[README.md](README.md), plus the adjacent multisite (#612) and Windows
separator (#557) reports. This is analysis and a plan, not an implementation;
the mechanics behind it are documented in [../paths.md](../paths.md).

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
[../paths.md](../paths.md)). The plan re-anchors checks at image roots; it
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

### Phase 1 — anchor the conversion-time checks at image roots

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

Decision needed before starting: the log file layout
(`log/conversions/doc-root/<source-rel>.md`). Keep the `doc-root/` folder for
existing sites (compatibility) and relax only the check, or switch to a
root-id layout with a migration. The log layout is cosmetic; the
conservative choice is to keep it and derive the rel-path from the matched
image root instead of the doc root (files stay unique per source either way).

Expected outcome: #344, #584 and the #614 realizer case stop failing;
#299's request is satisfied without a bypass constant; #585 (`Alias`)
becomes fully workable in image-roots mode. Write the failing caller-level
tests first (red), then flip; the pinned `SanityCheckTest` cases keep passing
since they test the method, not the callers.

### Phase 2 — make abs-path the canonical image-root definition

Store `abs-path` for every image root in the config/wod-options (keep
`rel-path` as a redundancy when it is computable). This removes the rel-path
fragility that #335 exposes (symlinked `wp-content` with a physical
`WP_CONTENT_DIR` - the unsolved case sketched in the comments inside
`PathHelper::getRelPathFromDocRootToDirNoDirectoryTraversalAllowed()`), and
it is much simpler than implementing the symlink-collector sketched there.
#305 (subfolder) already works - pinned by
`PathHelperDocRootTest::testRelPathToSubfolderInstallIncludesTheSubfolder`.

### Phase 3 — reconcile the multisite destination convention

Pick one convention for `sites/<id>` in the cache path:
`Paths::destinationRoot()` appends it (#510) while the conversion pipeline
strips it (#612 pin). Decide, migrate if needed, update the pin in
`DestinationConsistencyTest`. Coordinates with #593/#478 if the multisite
work grows beyond this.

### Phase 4 — Windows and prefix-matching polish

- Teach the `fixAbsPathToUseUnresolvedDocRoot()` join about
  `DIRECTORY_SEPARATOR` (the pinned Windows backslash gap).
- Replace the naive prefix/substring matches (the sibling-dir quirk in
  `fixAbsPathToUseUnresolvedDocRoot()`, the `strpos(...) !== false` in the
  destination root loop) with path-boundary comparisons.
- #557 (Windows separators) gets a proper review alongside.

Low priority: these do not correspond to open reports (except #557) and the
quirks are pinned.

## Issue disposition

| Issue | Phase | Note |
| --- | --- | --- |
| #344 destination outside doc root | 1 | the pinned reject case |
| #584 doc root does not match install | 1 | same failure, reported twice |
| #614 symlinked release dir (realizer) | 1 | nginx + published README rules; realizer anchors at cache root |
| #299 bypass request | 1 | satisfied by relaxation, no constant needed |
| #585 Apache `Alias` | 1 | works in image-roots mode afterwards |
| #335 symlinked wp-content, physical path | 2 | abs-path definitions |
| #305 WP in subfolder | none | already works, pinned |
| #612 multisite destination | 3 | convention decision |
| #557 Windows separators | 4 | review with the join fix |

## Verification strategy

- Unit suite on Windows **and** Linux (symlink tests only run on Linux; the
  plain `php:8.3-cli` container is enough - see `docs/paths.md`).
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
