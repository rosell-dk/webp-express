# The environment baseline and the .htaccess foundation

Two stored sets, two lifetimes (#690 naming decision, 2026-12-31):

- **`.htaccess` foundation** (`webp-express-htaccess-foundation`, via
  `HTAccessFoundation`): what the rules on disk were *built from* —
  `capability-tests`, `wod-url-path`, `image-roots` (as embedded). Stamped
  only at rule generation. See
  [htaccess-capability-tests.md](htaccess-capability-tests.md) for the
  capability entry.
- **Environment baseline** (`webp-express-environment-at-generation`, via
  `EnvironmentCheck`): the cheap per-save facts drift detection compares
  against — the three doc-root flags and `document-root`. Stamped by
  `Config::saveConfiguration()` on every save. It answers: *"what did the
  platform look like when the configuration was last saved?"*

`EnvironmentCheck::getStoredSnapshot()` merges the two into one stored set
for its consumers (drift comparison, CacheMover) — baseline keys, plus
`image-roots` from the foundation. The baseline keys:

| Key | Producer | Meaning |
| --- | --- | --- |
| `doc-root-available` | `PathHelper::isDocRootAvailable()` | Is `DOCUMENT_ROOT` available? |
| `doc-root-resolvable` | `PathHelper::isDocRootAvailableAndResolvable()` | …and resolvable to this installation? |
| `doc-root-usable-for-structuring` | `Paths::canUseDocRootForRelPaths()` | Can it anchor relative paths / doc-root structuring? |
| `document-root` | `$_SERVER['DOCUMENT_ROOT']` (or `null`) | The document root at save time |

## Its three roles (consumers)

### 1. Drift-detection baseline (#659) — the primary role

`EnvironmentCheck::detect()` compares the stored snapshot against a fresh
one (`compareSnapshots()`): doc-root flags, document-root, and image-root
*locations* (form flips rel-path ↔ abs-path are resolved against the
save-time document root and not reported as changes). On drift,
`runCheckAndRecover()` regenerates config, wod-options and rules — the
visitor-facing runtime (webp-on-demand / webp-realizer) works from the
generated files, so those must be rebuilt when the platform moved.

This role is about **both** generated artefacts: the `.htaccess` rules
(embed abs-paths, the wod URL path, doc-root-derived tokens) **and** the
wod-options file (embeds `image-roots` definitions the standalone scripts
use to locate files without WordPress). The snapshot is the baseline that
detects either having gone stale.

### 2. "Paths used in .htaccess" record (#665)

`Config::getStoredPathsUsedInHtaccess()` reads `wod-url-path` +
`image-roots` out of the .htaccess foundation. `HTAccessRules::arePathsUsedInHTAccessOutdated2()`
compares them (exact `!=`, unlike the location-aware drift comparison)
against what new rules *would* embed, to decide whether the rules need
updating on the next save; `lib/options/page-messages.php` shows the admin
warning listing what changed. This role is purely about the `.htaccess`
files: *what paths were baked into the rules at generation time.*

(`arePathsUsedInHTAccessOutdated2()` notes that a property missing in the
stored set does not trigger — pre-#665 configs are covered by role 1.)

### 3. CacheMover's "where did the old layout live?" record

`CacheMover::moveFromDocRootLayout()` reads the save-time `image-roots`
rel-paths to locate doc-root-layout cache folders that can no longer be
found via the (now unusable) document root, during the automatic
destination-structure flip in a recovery.

## When it is stamped — and a caveat

`Config::saveConfiguration()` stamps a fresh snapshot on **every** save,
with a rollback of the config if the snapshot write fails (#683). The
assumption in the code comments is that `saveConfiguration()` is "the
single funnel through which both [rules and wod-options] are regenerated".
That is true for the settings save (`saveConfigurationAndHTAccess()`
always calls `HTAccess::saveRules()`), but **not** for every caller:

- `saveConfigurationAndWodOptions()` (conversion-error recovery) stamps the
  snapshot without rebuilding the rules.
- A pause-only `saveConfiguration()` from `ConversionErrorRecovery` stamps
  it without rebuilding anything.

In those cases the *baseline* stops meaning "environment when the files were
written" and becomes "environment at last save" — which can *mask* a pure
doc-root flag flip in role 1 (the stored paths themselves no longer move:
`image-roots`/`wod-url-path` now live in the foundation and are only
stamped at generation, so role 2 is immune). This is the same class of
false-timestamp problem that #690 fixed for the capability results; for
the baseline flags it remains open (mitigated in practice by the
`image-roots` location/form comparison in `detect()`).

## Relation to the capability results (#690)

The capability tests (see [htaccess-capability-tests.md](htaccess-capability-tests.md))
are the purest "htaccess build input": they exist to tailor the rules, and
the store must record what the on-disk rules were built with. That makes
them kin to role 2 (`wod-url-path`, `image-roots` as embedded), *not* to
role 1's doc-root flags. The overlap is real but partial:

- `image-roots` serves roles 1, 2 and 3 — it is the only key with three
  masters, and the three uses even compare it differently (location-aware
  in role 1, exact in role 2).
- `wod-url-path` is role 2 only. Roles 1/3 never read it.
- The three doc-root flags + `document-root` are role 1 only.
- `capability-tests` would be role 2 only.

## Naming/structure decision (2026-12-31)

Decided after the deep dive above: **two foundations**. The lifetimes
genuinely differ — the baseline is cheap and stamped per save, the
.htaccess foundation is stamped only at rule generation — and a single
option would need either the false-timestamp trap closed by forcing
regeneration on saves that don't touch the generated files, or per-section
stamping that amounts to the same split. Drift recovery already
regenerates *both* artefacts together, and the expensive capability
probes are only re-run at rule generation, so check costs stay split by
key even though recovery is unified. `image-roots` lives solely in the
.htaccess foundation; the baseline's consumers merge it in via
`getStoredSnapshot()` (no duplication).

The candidates that were on the table:

1. **One foundation option** — e.g. `webp-express-generated-files-foundation`
   holding all keys, with the discipline documented per key. Simple, but
   keeps the "everything stamped together" trap that caused #690 — *unless*
   paired with a stricter stamping rule: stamp the foundation **only when
   both generated artefacts are actually (re)written**, and on any drift
   always regenerate both the wod-options file and the `.htaccess` rules
   together. The trap came from stamping without regenerating; if stamp
   and regeneration are inseparable, one option is honest. Checking can
   still be split by cost: the cheap environment keys can be compared
   frequently (daily cron, flag-triggered), while the expensive
   capability probes inside the same option are only re-run rarely
   (the periodic check proposed in #691) — the option is one, the
   *check intervals* are two. This variant also requires the caveat above
   to be closed: saves that don't regenerate the files (pause-only,
   wod-only) must not stamp the foundation.
2. **Two foundations** —
   - `webp-express-htaccess-foundation`: what the rules were built from:
     `capability-tests`, `wod-url-path`, `image-roots` (as embedded).
     Stamped only when rules are (re)generated.
   - `webp-express-wod-options-foundation` / drift baseline: doc-root
     flags, `document-root`, `image-roots` (as locations). Stamped when
     the generated files are written; compared by `detect()`.
     (`image-roots` would exist in both, stamped at the same generation
     moments but compared differently — duplication is the price of the
     separate lifetimes.)
3. **Keep two options, rename only** — snapshot → something like
   `webp-express-environment-at-generation`; capability results →
   something like `webp-express-htaccess-capabilities-at-htaccess-generation`.
   Honest names, current lifetimes, least churn.

Implemented as option 2 with the second option named for what it binds to
(`environment-at-generation`, not wod-specific — the baseline guards both
artefacts): `webp-express-htaccess-foundation` {`capability-tests`,
`wod-url-path`, `image-roots`} and `webp-express-environment-at-generation`
{doc-root flags, `document-root`}. The caveat in "When it is stamped"
remains open for the baseline keys (per-save stamping can mask a pure
flag flip on saves that don't regenerate; the `image-roots` comparison in
`detect()` still catches the location/form consequences).
