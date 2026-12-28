# Handoff notes: finishing the path-issues work

Companion to [path-issues.md](path-issues.md) (the plan), [../paths.md](../paths.md)
(the mechanics) and [../docker/README.md](../../docker/README.md) (the test
environments). Written 2026-12-28 at the end of a long session (Dec 21-28)
that completed phases 0-3 and prepared phase 4. **This document is
temporary: delete it once phase 4 has landed.** Everything durable has been
moved into the plan, the topic docs and the issue threads; this file adds
the session-specific state and the fix design details that are not written
anywhere else.

## 1. Quick-start checklist for the next session

1. `git status` - the tree should be clean, master at `772d879` or later,
   in sync with origin. All session work is committed and pushed.
2. Read this file + [path-issues.md](path-issues.md) (phases and
   dispositions) + [../paths.md](../paths.md) (mechanics, resilience
   matrix, "Fresh vs stored image roots").
3. The next task is **the phase 4 fix (#612)**. The complete design is in
   section 3 below - including one critical rule (the doubling rule) that
   is not in any other document. Do not re-derive it from scratch.
4. `docker info` first - Docker Desktop was down at times during the
   session. Four scenarios are (probably) still running with test data:
   8090, 8091, 8092, 8094 (see section 4 for reset commands).
5. Standing rules: never commit/push without explicit approval (one
   commit's worth of approval was already consumed by `772d879`); both
   test platforms required for every change; details in section 5.

## 2. Session record

Commits this session (all on origin/master, oldest first): `6b194a9` (merge
PR #655, trailing-slash document root), `ca59c56` (its follow-up: exact-match
amendment + path test matrix), `bef63a1` (path docs + plan), `ebd3dad`
(nginx + destination-structure docs), `120dad8` (move resilience, two-axis
analysis), `6245617`/`753d51f` (drift-recovery plan refinements, config-debt
ledger todo 013), `a5fabab` (phase 2: #335 verified and pinned),
`de17edf` (mingled lookup semantics, #658 edge case), `38751eb` (phase 3:
platform-change discovery + automatic recovery, #659), `dc3ea74` (recovery
flag found by inspection), `772d879` (docker suite: renames + eight
multisite scenarios, #660 - committed by the maintainer; the subject line
has a stray `", Refs #660` in it, cosmetic only, not worth rewriting
history over).

Issues closed: #654 (PR #655), #658 (found in review), #344, #584, #585,
#614, #299, #305, #335, #659 (created + closed this session), #660
(created + closed this session). Created and still open: **#656** (the
umbrella tracking issue for the whole path work), **#657** (log layout
migration, parked deliberately), plus #612 (the phase 4 fix itself).

Open items after phase 4: phase 5 (#557 Windows/prefix polish, low
priority), phase 6 (move-resilient image-roots rules investigation - the
maintainer is looking forward to it; design sketch in path-issues.md),
todo 013 (config placement debt, waits for the next forced migration),
#657, the `HTAccess::saveRules` mkdir hardening candidate (noted in
path-issues.md phase 4), the EnvironmentCheck multisite skip (deliberate),
and unrelated-but-P0 #635 (vendor update, prepared upstream).

## 3. The phase 4 fix (#612) - complete design

The analysis is on #612 (comment "Full analysis of the multisite
destination problem"): root cause, consequences by activation mode, the
immune structures. Read it first. This section is the implementation
design, refined during the session.

### 3.1 Convention and mechanism (settled with the maintainer)

The cache path of a sub-site image must contain `sites/<id>`. Mechanism:
**on multisite, the uploads image root is always the MAIN site's uploads
dir**, so `sites/<id>` flows through the relative path everywhere. The
main site's uploads dir is `wp-content/uploads`; sub-site sources live in
`wp-content/uploads/sites/<id>/...` and are therefore *beneath* the root -
which is what makes every consumer agree.

### 3.2 The doubling rule (CRITICAL - not written anywhere else)

`sites/<id>` can come from **either** the root append **or** the
rel-path - never both. `Paths::destinationRoot()` currently *appends*
`sites/<id>` for multisite blogs != 1 (#510). Once the uploads root is
main-based, `getRelDir()` against that root already yields
`sites/<id>/...` - so the append must be **REMOVED**, or URLs double it:
`.../webp-images/uploads/sites/4/sites/4/2026/x.jpg.webp`.

The append was a band-aid for the old behavior (getDestination omitting
`sites/<id>`); the fix moves `sites/<id>` into the rel-path, so the
band-aid goes. Worked math for every branch:

| Branch | Pre-fix, blog-4 context | Post-fix (root = main + append removed) |
| --- | --- | --- |
| getDestination, image-roots | root `uploads/sites/4` + rel `2026/x` -> `cache/uploads/2026/x` (WRONG - the #612 bug) | root `uploads` + rel `sites/4/2026/x` -> `cache/uploads/sites/4/2026/x` ✔ |
| getDestination, doc-root | `doc-root/wp-content/uploads/sites/4/2026/x` (correct - immune) | unchanged ✔ (the #612 analysis predicted immunity; scenario 8091 is green pre-fix and must stay green) |
| destinationRoot, image-roots | appended `uploads/sites/4` + caller rel `2026/x` -> URL correct pre-fix | `uploads` + rel `sites/4/2026/x` -> identical URL ✔ |
| destinationRoot, doc-root | `doc-root/wp-content/uploads` + rel `sites/4/2026/x` ✔ | identical ✔ |
| destinationRoot, mingled | `uploads/sites/4` URL + rel `2026/x` ✔ | main uploads URL + rel `sites/4/2026/x` -> identical ✔ |
| storeMingledOrNot | source under `uploads/sites/4` root ✔ | source under main uploads ✔ (mingled still applies to sub-sites, correctly) |
| .htaccess (uploads, both activation modes) | network: anchored on main uploads, captured `sites/4/...` in %2%3 ✔; per-site: anchored on `uploads/sites/4`, cache check `cache/uploads/%2%3` MISSING `sites/4` (the 7th failing check) | anchored on main uploads for both modes, capture `sites/4/...` ✔ - the per-site .htaccess stops being per-site |

### 3.3 Implementation checklist

1. `Paths::getUploadDirAbs()` and `Paths::getUploadUrl()`: on
   `is_multisite()`, switch to the main blog, take
   `wp_upload_dir(null, false)` basedir/baseurl, restore, and return that.
   **Cache the result in static properties** - `getAbsDirById('uploads')`
   is called per image by AlterHtmlHelper; `switch_to_blog` on every call
   is too expensive on multisite front-ends. Guard: only switch when
   `get_current_blog_id()` differs from the main blog id.
2. `Paths::destinationRoot()`: remove the `$extraPath = '/sites/' .
   get_current_blog_id()` append (the whole `if (is_multisite() ...)` block
   - the mingled branch returns the uploads url/abs and needs no change;
   post-fix those are main-based via `getUploadDirAbs/getUploadUrl`).
3. Audit every `destinationRoot(` caller - known: `Convert::convertFile`
   (destination-url construction), `AlterHtmlHelper::getWebPUrlInImageRoot`
   (the HTML-alteration URLs). Both use rel-to-`getAbsDirById(rootId)` and
   are fixed automatically by 1+2. Grep to be sure there are no others.
4. No change needed in: `getCacheDirForImageRoot` (image-roots and
   doc-root branches), `findImageRootOfPath`, the wod-side
   (`WebPOnDemand`/`WebPRealizer` use the *stored* def), `HTAccessRules`
   (anchors and cache conditions derive from `getAbsDirById`).
   `HandleUploadHooks` and `HandleDeleteFileHook` call
   `Convert::getDestination` with a fresh def - fixed automatically by 1.
5. `get_main_site_id()` is WP 4.9+; check the plugin's minimum WP version
   (readme.txt "Requires at least") first. Fallback if needed:
   `get_current_site()->blog_id`.
6. PHP 5.6: no `??`, no scalar type hints, `self::` statics only - run the
   phpcs scan (section 5) on every changed runtime file.

### 3.4 Red-first unit tests

- New `tests/unit/MultisiteUploadsRootTest.php`, following the
  `SymlinkedContentDirTest` pattern: **`@runInSeparateProcess` on the
  METHOD docblock, never the class** (PHPUnit 9 ignores class-level), plus
  `@preserveGlobalState disabled`; WordPress function stubs guarded with
  `function_exists`, constants defined inside the test method. Stub:
  `is_multisite() -> true`, `$GLOBALS['we_test_blog'] = 4`,
  `get_current_blog_id()` reads it, `switch_to_blog($id)`/`restore_current_blog()`
  set/reset it, `wp_upload_dir()` returns main uploads for blog 1 and
  `uploads/sites/4` for blog 4 (this asymmetry is what makes the test
  red pre-fix), `get_main_site_id() -> 1` (or stub the
  `get_current_site()` variant if that is what the implementation uses).
- Assertions (red before, green after): in blog-4 context,
  `Paths::getImageRootsDefForSelectedIds(['uploads'])` returns the MAIN
  uploads root (pre-fix: `uploads/sites/4`);
  `Paths::destinationRoot('uploads', image-roots DestinationOptions)` does
  NOT contain `sites/4` (pre-fix: it does - the doubling rule).
- Also assert the convention pin: `ConvertHelperIndependent::getDestination`
  for a source in `uploads/sites/4/...` with a main-rooted def returns
  `.../webp-images/uploads/sites/4/...` (this passes pre-fix when fed the
  def manually - the red part is the def construction and destinationRoot).
- `DestinationConsistencyTest::testSubsiteUploadsRootStripsSitesSegmentFromDestination`
  pins the OLD convention (def rooted at `uploads/sites/4` -> destination
  without `sites/4`). Post-fix defs never look like that; update the pin to
  the new convention (main-rooted def -> destination WITH `sites/4`) and
  note in its comment that legacy pre-fix configs may contain site-rooted
  defs (see 3.5).

### 3.5 Legacy configs - the migration insight (evaluate, likely needed)

Pre-fix, **per-site-activated** multisite installs have (a) stored
wod-options defs rooted at `uploads/sites/<id>` and (b) WebP Express
`.htaccess` files in `uploads/sites/<id>/`. Post-fix, the plugin writes to
the shared `wp-content/uploads/.htaccess` - but the stale sub-site
`.htaccess` files **shadow** it: Apache per-directory mod_rewrite rules in
a deeper `.htaccess` replace the parent's, so sub-site requests would
still run the stale (broken) rules. (Related old report: #478, stale
.htaccess in subsite upload folders.) Network-activated installs are fine
(they were main-rooted all along; only their fresh-side was broken).

Recommendation: implement the fix together with **migration 19** (bump
`WEBPEXPRESS_MIGRATION_VERSION` in `AdminInit`): on multisite, regenerate
config + wod-options + rules (`Config::regenerateConfigAndHtaccessFiles()`
- the proven migration path) and deactivate the plugin's rules in every
sub-site `uploads/sites/<id>/.htaccess` (they carry the WebP Express
marker; `HTAccess::deactivateHTAccessRules()` runs at the start of
`saveRules()` - check whether it can cover these dirs or extend it). This
also refreshes the stored defs, closing the legacy-def gap. Decide with
the maintainer whether the migration is in the same commit.

### 3.6 Scenario verification (the definition of done)

For each of the eight scenarios (ports 8090-8097), from its folder:

```powershell
docker compose down -v
docker compose up -d
Start-Sleep -Seconds 5
docker compose run --rm cli sh /var/www/html/wp-content/plugins/webp-express/docker/multisite-shared/setup.sh
docker compose run --rm cli wp eval-file /var/www/html/wp-content/plugins/webp-express/docker/multisite-shared/verify.php
```

Pre-fix expected results (measured 2026-12-23): doc-root scenarios pass
11/11; image-roots fail 6/11 (subdir-network and subdomain-network) or
7/11 (subdir-persite - the extra failure being delivery not even served
as image/webp). **Post-fix definition of done: all eight green 11/11.**
Plus: Windows AND Linux unit suites green (416 tests pre-fix; the new
tests add to that), phpcs 5.6 clean, changelog entries in BOTH
`docs/release-notes.md` and `README.txt` (#612; credit
**tcharbonnier-gp-aviva** - check their GitHub profile for a location for
the README.txt credit; never guess), the commit message ends with the AI
disclosure line, and a closure comment on #612 summarizing fix + tests +
verification. Also update `docs/paths.md` ("Fresh vs stored image roots"
describes the uploads root as context-dependent - the fix removes that)
and mark phase 4 done in `path-issues.md`.

## 4. The scenario environments - operational notes

Full guide: `docker/README.md`. The essentials the next session needs:

- Scenarios: `docker/multisite-{subdir,subdomain}-{network,persite}-{imageroots,docroot}`,
  ports 8090-8097. Shared build + scripts in `docker/multisite-shared/`
  (Dockerfile, `setup.sh`, `configure.php`, `verify.php`).
- The site URL is `http://localhost:<port>` - port included - so browsing
  and sub-site admin (`/site2/wp-admin/`) work with zero hosts-file setup.
- `setup.sh` is idempotent; `configure.php` saves settings through the
  plugin's own save path in the right blog context (per-site mode saves
  from each site's own context - post-fix all sites produce the same def).
- The plugin repository is bind-mounted: **code edits are live**; only
  compose/Dockerfile changes need `docker compose up -d --build`.
- PowerShell renders docker's stderr progress as red errors with "Exit
  code 1" - cosmetic; read the actual output lines.
- Verify exit code and the tally line ("N of 11 checks failed") are the
  truth; the six gotchas (WORDPRESS_CONFIG_EXTRA eval, `--url` pin,
  root .htaccess rewrite rules, .htaccess writer no-mkdir, cli is not a
  web server / self-test host `wordpress:80`, raw-socket HTTP in verify)
  are documented in `docker/README.md`.

## 5. House rules (as observed this session - the maintainer's expectations)

- **Never commit or push without explicit approval.** Approval is usually
  per-commit; sometimes granted in advance for one named commit (that is
  how `772d879` happened). Propose the message; wait for the word.
  Exception: minor docs/triage maintenance may be committed right away.
- Commit messages: short imperative subject, body only when it adds
  context, `Refs #N`/`Closes #N`, `[no-ci]` for docs-only, ending with
  `_Written with AI assistance (model: <model>, provider: <provider>)._`.
- Issue workflow: analysis comment on the issue BEFORE the fix; red test
  first, then fix, then verify; changelog in BOTH release-notes files,
  credit reporters (with location only when known); after the closing
  commit is pushed, a plain-language closure comment on the issue.
- Verification standard: unit suite on **both** platforms -
  `php vendor-dev\phpunit\phpunit\phpunit --no-coverage` (Windows,
  PHP 8.4) and
  `docker run --rm -v C:\code\webp-express:/repo -w /repo php:8.3-cli php vendor-dev/phpunit/phpunit/phpunit --no-coverage --cache-result-file /tmp/.phpunit.cache`
  (symlink-dependent tests skip on Windows). PHP 5.6 scan on changed
  runtime files: `php vendor-dev\squizlabs\php_codesniffer\bin\phpcs <file>`
  (exit 0 = clean).
- PHPUnit gotchas hit this session: `@runInSeparateProcess` must be on the
  method; `wp eval-file` includes files in a function scope, so `global`
  accumulation breaks - use static properties (see `verify.php`).
- The maintainer values: root-cause analysis over symptom fixes, known
  quirks pinned rather than silently fixed, plan docs kept current
  (phases marked done, disposition table updated), and a firm warning
  against over-engineering.
- There is a standing invitation (now in AGENTS.md) to improve AGENTS.md
  when it adds real value - without bloating it.
- Fresh webp-convert source for vendor updates lives at
  `C:/code/php-libraries/webp-convert` (project reference), NOT
  `C:/code/webp-convert`.

## 6. Pointers into the threaded knowledge (do not re-derive)

| Topic | Where |
| --- | --- |
| Multisite root cause, consequences, convention | #612 comment "Full analysis of the multisite destination problem" |
| Environments build + live validation + gotchas | #660 technical comment; `docker/README.md` |
| Path mechanics, move-resilience matrix, two axes, CondPattern limitation | `docs/paths.md` |
| Phase 6 design sketch (REQUEST_URI capture + token-OR-abs checks) | `path-issues.md` phase 6 |
| Platform-change recovery design + debugging history | #659 comment thread; `EnvironmentCheck` docblocks |
| Flag mechanics, cron gotchas (spawn unreliability, 10-minute dedup) | #659 comments; `WodConfigLoader::plantRecoveryFlag` docblock |
| Config debt (document-root / paths-used-in-htaccess placements) | `docs/todos/013-config-file-debt.md` |
| Windows backslash gap + naive-prefix quirks (pinned, phase 5) | `tests/unit/PathHelperDocRootTest.php` pins |
