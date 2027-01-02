# The runtime-config foundation

The plugin writes two runtime config files that depend on the platform
environment and are read outside the normal WordPress-side path
recomputation:

- the `.htaccess` rules (which embed paths, the wod URL path and are
  tailored by the `.htaccess` capability probes), and
- `wod-options.json` (which embeds image-root definitions and the
  capability results used by the standalone scripts).

## Storage

Since #694, what those files were built from lives in a single site option,
`webp-express-runtime-config-foundation`, accessed through
`RuntimeConfigFoundation` (`lib/classes/RuntimeConfigFoundation.php`). The
option was renamed from `webp-express-generated-files-foundation` in #700;
it never shipped, so no migration is needed (uninstall still deletes the
old name for dev installs).

| Key | Meaning |
| --- | --- |
| `capability-tests` | The HTTP loopback probe results the rules were tailored with (`Config::runCapabilityTests()`) |
| `wod-url-path` | The URL path embedded in the rules for the on-demand scripts |
| `image-roots` | The image-root definitions embedded in the rules/wod options. Since #696 generated definitions carry `abs-path` always plus optional `rel-path`; legacy either/or shapes are kept verbatim until regeneration stamps fresh ones |
| `doc-root-available`, `doc-root-resolvable`, `doc-root-usable-for-structuring` | Doc-root availability flags used for drift detection (#659) |
| `document-root` | The document root at generation time |

This replaces the brief #684 placement of results and paths in a
`webp-express-environment-snapshot` option (that code never shipped in a
release). Legacy placements inside the main config
(`environment-when-config-was-saved`, `paths-used-in-htaccess`,
top-level `document-root` and `base-htaccess-on-these-capability-tests`)
are still read tolerantly for not-yet-migrated configs and are extracted
into the foundation by `ConfigToDatabaseMigrator`. Values are moved
verbatim, not re-stamped, so drift detection keeps comparing against the
actual last generation.

## Stamping rule

The foundation is stamped **only after a successful full generation**:
`RuntimeConfigGenerator::saveConfigurationAndHTAccess()` stamps it after
both `.htaccess` and `wod-options.json` are in their intended state (the
wod-options file is written or removed when not needed) and the
`update_site_option()` write succeeds. On a failed write the previous
foundation stays in place, so drift/outdated detection still sees that the
files were not rebuilt.

`RuntimeConfigGenerator::saveConfigurationAndHTAccess()` returns a
`GenerationResult` (#698) with explicit fields for each stage (config
saved, wod-options in its intended state, rules saved, foundation stamped)
and a `rulesResult` detail for messages. Callers check
`$result->isFullSuccess()` for the complete outcome (config + wod side,
rules and foundation stamp); `$result->failedStage()` identifies the
first stage that did not succeed. A rules or foundation-stamp failure
never counts as full generation success.

Saves that do not regenerate the files do **not** advance the foundation:

- a config-only/pause-only `Config::saveConfiguration()` does not touch it;
- a wod-only save via
  `RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests()`
  does not touch the foundation and refuses to write an incomplete
  wod-options file unless the stored capability set is complete
  (`RuntimeConfigFoundation::isCompleteCapabilityTests()`);
- `RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded()`
  does not touch it when a complete stored set exists; when results are missing
  or incomplete it routes through the full generation funnel (which fills
  the missing probes and stamps the foundation together with rules and
  wod-options). Note that those probes are HTTP loopback requests and must
  not run during a plugin update or maintenance;
- if the environment changed, the old baseline remains so drift is still
  detected and recovery regenerates both runtime config files together;
- the migration finalizer may write `wod-options.json` early, but leaves the
  foundation unchanged until the deferred full regeneration runs;
- plugin reactivation goes through the full generation funnel so the
  foundation is stamped together with both runtime config files.

The foundation update itself is a plain site-option update, not a
compare-and-swap transaction. Concurrent generations (e.g. cron and an
admin save) can interleave; the last write wins and the next drift check
will recover. WordPress core provides no CAS primitive for site options, so
this is a known limitation rather than something the plugin can make truly
atomic across files and the database.

The capability results used for a generation are passed explicitly through
the generation path (including the historical `modHeaderWorking` /
`canRunTestScriptInWOD*` fill-ins) and are what gets stamped, so transient
results cannot evaporate or disagree with the on-disk rules.

## Why one option (not two)

The cheap doc-root flags can be **checked** more often than the expensive
capability probes, but the stored baseline must not advance without
regenerating the files. Once baseline stamping is tied to generation (to
avoid false timestamps), both sets share the same write moment, so splitting
them into two options adds only merge/partial-write complexity. Check
frequency stays independent: compare the cheap keys often; run probes only
at regeneration or in the periodic check proposed in #691. Any drift
regenerates both runtime config files together.

## Consumers

- `EnvironmentCheck::detect()` compares the stored foundation against the
  current environment for drift detection (#659), using
  `EnvironmentSnapshot::getStoredSnapshot()` and `compareSnapshots()`;
  `EnvironmentSnapshot` also serves `CacheMover`.
- `Config::getStoredPathsUsedInHtaccess()` reads `wod-url-path` and
  `image-roots` for the outdated-rules check and the settings-page warning
  (#665).
- `RuntimeConfigFoundation::getCapabilityTests()` feeds `HTAccessRules`,
  `WodOptions::generate()`,
  `WodOptions::isNeeded()`, `SelfTestHelper` and page messages.
- Copying the capability results into the generated `wod-options.json`
  under the historical `base-htaccess-on-these-capability-tests` key is
  preserved for the standalone scripts.
