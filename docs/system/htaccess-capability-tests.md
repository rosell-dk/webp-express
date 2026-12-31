# .htaccess capability tests: when they run, where they are stored, what they are used for

The capability tests are HTTP loopback probes against the serving stack:
small test files are planted under `wp-content/webp-express/htaccess-capability-tester`
and requested over HTTP, to learn what the server's `.htaccess` processing
actually does. They are implemented in `HTAccessCapabilityTestRunner`
(`lib/classes/HTAccessCapabilityTestRunner.php`, on top of the vendored
`htaccess-capability-tester`) and bundled by `Config::runCapabilityTests()`
(`lib/classes/Config.php`):

| Key | Probe |
| --- | --- |
| `passThroughHeaderWorking` | Does a request header set by a rewrite rule (`Header`/env passthrough) arrive in PHP? |
| `passThroughEnvWorking` | Does an environment variable set by a rewrite rule arrive? |
| `modRewriteWorking` | Is mod_rewrite active and processing our rules? |
| `modHeaderWorking` | Is mod_headers loaded/working? |
| `canRunTestScriptInWOD` | Can the `wod/ping.php` test script be reached and executed? |
| `canRunTestScriptInWOD2` | Same, for the second on-demand script (`wod2/`) |

Each value is `true`, `false`, or `null` (could not be determined). The
probes are expensive (real HTTP requests, 10s timeout each) and, taken
together, can only pass when the serving stack actually processes our
`.htaccess` rules.

## When they run

Only when generated files are (re)written — never on config load
(`Config::fix()` deliberately does not run them):

- `Config::saveConfigurationAndHTAccess()` — when no stored results exist,
  **or** the rewrite rules need updating. This is the settings-save path
  (`lib/options/submit.php`), the migration/regeneration path, and the
  forced path used by the platform-change recovery (#659).
- `Config::saveConfigurationAndWodOptions()` — when no stored results
  exist (used by the conversion-error recovery fallback, #687).
- `HTAccessRules::setInternalProperties()` — fallback when rules are
  generated with no stored results: the full set is run there, and the same
  method also fills in `modHeaderWorking`, `canRunTestScriptInWOD` and
  `canRunTestScriptInWOD2` individually when they are missing from an
  otherwise stored set (historical compromise: those three must not force
  a rule regeneration on their own). Generation is only reached from
  `HTAccess::saveRules()` (the real write path), and since #690 the merged
  set is persisted from there (best effort) — see the invariant below.

Consequence: stored results can be arbitrarily old. A hosting change that
flips a capability is only noticed at the next settings save or
regeneration. A periodic re-check (monthly-ish, notify or self-heal) is
proposed in #691.

## Where they are stored

Since #690, under the `capability-tests` key of the **.htaccess
foundation** (`webp-express-htaccess-foundation` site option, accessed only
through `HTAccessFoundation` in `lib/classes/HTAccessFoundation.php`) —
the foundation holds all the build inputs of the rules on disk
(`capability-tests`, `wod-url-path`, `image-roots`):

- `HTAccessFoundation::getCapabilityTests($config = null)` — primary store
  is the foundation; for backwards compatibility a legacy top-level
  `base-htaccess-on-these-capability-tests` value carried by the given
  config is honoured (configs the file→database migration has not reached
  yet, and fabricated configs in tests). The brief #684 placement inside
  the environment snapshot never shipped, so it needs no fallback.
- `HTAccessFoundation::saveCapabilityTests($results)` — merges fresh
  results into the foundation; called by `Config::saveConfiguration()`
  when fresh results are passed in, and by `ConfigToDatabaseMigrator` when
  extracting the released in-config values.
  `HTAccessFoundation::saveBuildInputs($capTests)` additionally records
  the `wod-url-path` and `image-roots` used at generation time.
- `Config::saveConfiguration()` stores fresh results **best effort, after**
  config and environment baseline have been saved successfully: a failed
  write does not fail or roll back the save; the previously stored results
  simply remain in effect.
- A copy is also published into the generated wod-options file under the
  historical key `base-htaccess-on-these-capability-tests`, because the
  standalone scripts read it from there (`Config::generateWodOptionsFromConfigObj()`).

They are deliberately **not** part of the environment baseline
(`webp-express-environment-at-generation`, see
[environment-snapshot.md](environment-snapshot.md)): the baseline is cheap
and stamped on every save, the probes are expensive and refresh only when
files are rewritten. `compareSnapshots()` never reads the results.

### The invariant: the store records the build inputs

Plainly said, the tests exist in the first place to tailor the `.htaccess`
files. The stored results are therefore not "the latest probe outcome" in
the abstract — they are **the results the on-disk `.htaccess` files were
built with**. Everything above follows from keeping that true:

- Results are refreshed only as part of (re)building the generated files,
  and the rules are then generated from the stored set. `Config::saveConfigurationAndHTAccess()`
  always regenerates the rules after saving, so on that path the invariant
  holds by construction — including when the best-effort write of fresh
  results fails (the rules are then built from the previous stored set,
  which is still what the store holds).
- `HTAccessRules` persists even its transient runs/fill-ins for exactly
  this reason: values used to tailor a generation must not evaporate.
- Two windows where store and rules can briefly disagree, both converging
  at the next settings save (which regenerates the rules unconditionally):
  `saveConfigurationAndWodOptions()` (conversion-error recovery) can store
  fresh results to publish a wod-options file without rebuilding the
  rules; and the migration finalizer can publish wod-options immediately
  while deferring `.htaccess` regeneration (#683).
- Corollary for #691 (periodic re-check): a fresh probe that disagrees with
  the store means "the rules on disk were built for a different server
  than the current one". The meaningful reactions are *regenerate the
  rules* or *tell the admin to* — silently overwriting the store would
  destroy the record of what the current rules assume.

## What they are used for

1. **Tailoring the .htaccess rules (main purpose).** `HTAccessRules` turns
   the stored results into "definitely available/unavailable" flags
   (`modHeaderDefinitelyUnavailable`, `passThroughHeaderDefinitely*`,
   `passThroughEnvVarDefinitely*`, `canDefinitelyRunTestScriptInWOD*`) and
   picks rule variants accordingly: whether the source path is passed to
   the scripts via environment variable, request header, or query string;
   whether `mod_headers` directives can be used; and which extra rules
   (ping reachability) are safe to emit. Unknown (`null`) always falls back
   to the more portable variant.
2. **Deciding whether the wod-options file is needed at all.**
   `Config::isWodOptionsFileNeeded()`: when both redirections are off, the
   server is positively Apache/LiteSpeed, and `modRewriteWorking` +
   `passThroughEnvWorking` are both `true`, the generated wod-options file
   — which contains converter API keys — is removed instead of written.
   In every case that cannot be positively proven (e.g. nginx with
   hand-written rules) the file is kept. This is fail-safe by design.
3. **Standalone delivery decisions.** `WebPOnDemand` reads the copy in
   wod-options to decide whether the source path arrives via the
   `HTTP_REQFN` request header ("header magic").
4. **Admin guidance.** `lib/options/page-messages.php` warns on the
   settings page when `canRunTestScriptInWOD` is known to be false, and
   `SelfTestHelper` includes the stored results (plus fresh
   `htaccessEnabled`/`modRewriteWorking`/`modHeadersLoaded` probes) in the
   self-test/system-info dump used for support.

## The warm-server loop, and its cooldown guard (#690 follow-up)

When platform drift makes delivery fail, the standalone scripts plant the
`platform-change` flag; the next WordPress request consumes it and runs
`EnvironmentCheck::runCheckAndRecover()`, which force-regenerates
everything — including re-running these probes. If the regeneration keeps
failing, the old snapshot stays, delivery keeps failing, the flag gets
re-planted, and the cycle would repeat on every page view.

Guard: `EnvironmentCheck::isRecoveryCoolingDown()` — after a failed
recovery attempt (recorded in the `webp-express-platform-change-event`
option, including the `Config::fix()` failure path), further attempts are
skipped for one hour (`RECOVERY_COOLDOWN`); the daily cron baseline still
retries. This bounds the loop to at most one full regeneration attempt
per hour instead of one per page view. Note the guard keys off the
recorded event: a recovery that dies with an exception before recording
one is not covered.
