# Bulk Convert: report overview

**Last reviewed:** 2026-12-20
**Status:** analysis. Issues are created per root cause as work starts: BC-1 is
[#652](https://github.com/rosell-dk/webp-express/issues/652), BC-2 is
[#651](https://github.com/rosell-dk/webp-express/issues/651) (fixed in 0.26.0).
**Sources:**

- Open GitHub issues: `docs/triage/open-issues.md` snapshot plus live `gh issue view`
  for the bulk-related ones.
- WordPress.org support forum: all 37 listing pages crawled (1,717 topics),
  filtered for bulk/conversion reports. 53 topics have "bulk" in the title;
  more were pulled by symptom (timeout, stuck, JSON error, memory, multisite).
- Code: `lib/classes/BulkConvert.php`, `lib/options/js/bulk-convert.js`,
  `lib/classes/Convert.php`, `lib/classes/CLI.php`,
  `lib/classes/ConvertHelperIndependent.php`, `lib/classes/Destination.php`,
  `lib/classes/WCFMApi.php`.

This file groups the reports by **root cause**, not by report. Most of the
forum traffic is the same handful of failure modes seen from different hosts.
Forum links are listed once per root cause, and every analysed topic is mapped
in [Appendix A](#appendix-a-forum-topic-map).

The GitHub queue already has a "Bulk Convert robustness" section in
[`README.md`](README.md). This document is the deeper analysis behind it.

---

## TL;DR

Bulk Convert is one browser-orchestrated loop around an unpaginated server-side
scan. It has no persistence, no retry and no per-file protection. That shape
explains almost every report:

| ID | Root cause | Priority |
| --- | --- | --- |
| BC-1 | The whole library is listed in one AJAX request. Big sites time out, 500 or return invalid JSON before conversion even starts. | **P0** |
| BC-2 | One failed request stops the whole run permanently. The JS throws on its own error path and never advances the queue. | **P0** |
| BC-3 | Progress is not persisted, and "already converted" detection can disagree with where files were written. Restarting begins at the beginning. | **P1** |
| BC-4 | A single large/hard image can exhaust time or memory and crash PHP-FPM; nothing guards or records it. | **P1** |
| BC-5 | WP-CLI is the only practical server-side path, but it is rough (time limit, forced low-memory, no batching/resume, no single-file mode, no cron example). | **P1** |
| BC-6 | UI and resource behaviour: unbounded log, no progress/ETA, no throttle, hidden error text. CPU and browser both suffer. | **P1** |
| BC-7 | Path / document-root / multisite misdetection surfaces as bulk failures. Already tracked as one P1 design problem. | **P1** (existing) |
| BC-8 | Data-loss reports (missing media, deleted originals). Unconfirmed; no code path deletes originals. Needs investigation and a reply, not a blind fix. | **P0 (investigate)** |

The big architectural fix is **BC-1 + BC-2 + BC-3 together**: a chunked,
resumable job with a persisted queue and honest progress reporting. Fixing only
the JS or only the listing would leave the other half of the reports standing.

---

## How Bulk Convert works today

1. `openBulkConvertPopup()` posts `action=list_unconverted_files`
   (`lib/options/js/bulk-convert.js:7`).
2. `BulkConvert::processAjaxListUnconvertedFiles()` (`BulkConvert.php:302`)
   calls `getList()`, which walks every selected image root synchronously with
   `getListRecursively()` (`BulkConvert.php:80`) and echoes the entire list as
   one JSON document.
3. The JS keeps the whole list in memory (`window.webpexpress_bulkconvert`),
   then converts **one file per AJAX request** via `action=convert_file`
   (`bulk-convert.js:223`).
4. Each request boots WordPress, runs `Convert::processAjaxConvertFile()`
   (`Convert.php:203`) and `Convert::convertFile()` (`Convert.php:54`).
5. When a request returns, the JS appends a line to the log and calls
   `convertNextInBulkQueue()` again.

There is no server-side job, no queue table, no checkpoint, no retry and no
`set_time_limit()` anywhere in `lib/` (verified by grep).

---

## BC-1 — Listing the whole library in one request

**Priority: P0**
**Issue:** [#652](https://github.com/rosell-dk/webp-express/issues/652)
**Symptoms:** "Receiving list of files to convert..." forever; `Error: timeout`;
`500` from `admin-ajax.php`; empty response; `Unexpected EOF` / `Unexpected end
of JSON input`; white screen; works when scope is narrowed to themes.

**Evidence**

- GitHub: #576 (bulk timeout on huge uploads; WP-CLI workaround; users still hit
  it in 2024/2025), #389 (500 + JSON error), #580 (large lists, one file per
  request), #601 (wants server-side trigger), #592 (adjacent: PHP time limit).
- Forum:
  - [Error: timeout](https://wordpress.org/support/topic/error-timeout-3/) (Jul 2026)
    — raised `max_execution_time` to 50000 and still times out, because the JS
    timeout is 30 s.
  - [admin-ajax timeout when searching for images to bulk convert](https://wordpress.org/support/topic/admin-ajax-timeout-when-searching-for-images-to-bulk-convert/) (Oct 2023)
    — workaround was editing the hardcoded 30000 ms.
  - [Bulk conversion timeout](https://wordpress.org/support/topic/bulk-conversion-timeout/) (Mar 2023)
  - [Bulk Image convert timeout error](https://wordpress.org/support/topic/bulk-image-convert-timeout-error/) (Aug 2022)
  - [TimeOut Error](https://wordpress.org/support/topic/timeout-error-18/) (Apr 2022)
  - [Bulk Convert Error: timeout](https://wordpress.org/support/topic/bulk-convert-error-timeout/) (Nov 2020)
  - [Bulk convert gets stuck – Unexpected EOF](https://wordpress.org/support/topic/bulk-convert-gets-stuck-unexpected-eof/) (May 2020)
  - [Please Help Bulk Convert Not Working](https://wordpress.org/support/topic/please-help-bulk-convert-not-working/) (May 2020)
  - [Bulk Convert Stuck](https://wordpress.org/support/topic/bulk-convert-stuck/) (Jul 2019)
  - [Bulk convertion on large site](https://wordpress.org/support/topic/bulk-convertion-on-large-site/) (Sep 2019, 200k images)
  - [Paginated bulk-converter or a bulk-converter via WP-CLI?](https://wordpress.org/support/topic/paginated-bulk-converter-or-a-bulk-converter-via-wp-cli/) (Nov 2019, 90k images)
  - [Can't convert 223122 images: browser page stop working](https://wordpress.org/support/topic/cant-convert-223122-images-browser-page-stop-working/) (Apr 2019)
  - [The ajax call did not return valid JSON, as expected.](https://wordpress.org/support/topic/the-ajax-call-did-not-return-valid-json-as-expected/) (Mar 2021)

**Why it happens**

- `getList()` builds the full array in memory, then `wp_json_encode()`s it in a
  single response. For 100k+ files this is tens of MB of PHP arrays plus a huge
  response body.
- No `set_time_limit()` in the endpoint, so shared-host 30 s limits kill it.
- The JS has a hardcoded 30 s timeout (`bulk-convert.js:16`), which fires even
  when PHP is allowed to run longer.
- Any notice/warning printed before the JSON corrupts the response; the JS then
  reports "did not return valid JSON".
- A PHP fatal returns an HTML/empty body with 500; the JS has no useful handling
  for that (see BC-2).

**Direction**

Paginate the scan. The endpoint should return a batch (e.g. 500-1000 files or
one directory at a time) with a cursor, and the JS should request the next batch
until done. Also: call `set_time_limit()` (or document a server requirement),
raise/make configurable the JS timeout, return JSON error envelopes on failure,
and show a running count while scanning. Long term this can share the queue
with BC-3/BC-5 so a huge library is a server-side job.

**Tests**

- `BulkConvert::getListRecursively()` unit tests for the filter matrix (added
  with this analysis, see below).
- Once batching exists: a test that a batch cursor returns every file exactly
  once, across nested directories and mixed image types.
- A test that an unreadable/nonexistent root yields an empty batch, not a fatal.

---

## BC-2 — One failed request stops the run forever

**Priority: P0**
**Issue:** [#651](https://github.com/rosell-dk/webp-express/issues/651)
**Status:** fixed in 0.26.0. The analysis below describes the code before the fix.
**Symptoms:** conversion stops on one image and never continues; random stops;
`Uncaught SyntaxError: Unexpected token o in JSON at position 1`;
`[object Object] is not valid JSON`; only Pause/Resume or reopening helps (and
reopening restarts the scan).

**Evidence**

- GitHub: #372 (JS error), #389 (`Unexpected token o`), #316 (stuck on a file).
- Forum:
  - [Bulk Converter hangs up on a certain image](https://wordpress.org/support/topic/bulk-converter-hangs-up-on-a-certain-image-webp-express-bulk-convert-stopped/) (Nov 2024)
  - [Plugin keep stopping converting after few files (recorded a video)](https://wordpress.org/support/topic/plugin-keep-stopping-converting-after-few-files-recorded-a-video/) (Jul 2024)
  - [Bulk Converter hangs up on a certain image.](https://wordpress.org/support/topic/bulk-converter-hangs-up-on-a-certain-image/) (Feb 2024)
  - [Bulk converter– caught SyntaxError: "[object Object]" is not valid JSON](https://wordpress.org/support/topic/bulk-converter-caught-syntaxerror-object-object-is-not-valid-json/) (May 2023)
  - [bulk conversion stucked at one picture.](https://wordpress.org/support/topic/bulk-conversion-stucked-at-one-picture/) (Aug 2021)
  - [Bulk Converting is stopping](https://wordpress.org/support/topic/bulk-converting-is-stopping/) (Jun 2021)
  - [Bulk convert gets stuck](https://wordpress.org/support/topic/bulk-convert-gets-stuck/) (Mar 2021)
  - [Bulk conversion stopping randomly](https://wordpress.org/support/topic/bulk-conversion-stopping-randomly/) (Apr 2020)
  - [Bulk Convert bug with long image](https://wordpress.org/support/topic/bulk-convert-bug-with-long-image/) (Feb 2020)
  - [Stuck](https://wordpress.org/support/topic/stuck-15/) (Aug 2022)

**Why it happens**

`responseCallback()` in `bulk-convert.js` has two parsing passes:

- `bulk-convert.js:272` handles the AJAX-error object:
  `typeof response.requestError !== 'boolean' ? JSON.parse(response) : {...}`.
- `bulk-convert.js:282` then runs `JSON.parse(response)` unconditionally,
  overwriting the guarded result.

So on a network error, a 500 or a timeout, `response` is `{requestError:true}`
and `JSON.parse` throws. The exception escapes the callback, the queue pointer
is never incremented, and the run is dead with no message. The same happens for
any non-JSON body (HTML error page, empty response).

A second dead end: when the nonce is fully expired the server returns
`stop: true` (`Convert.php:211`), and the JS `return`s without advancing or
telling the user (`bulk-convert.js:327`).

**Direction**

- Fix the double parse and wrap parsing in `try/catch`.
- On a failed request: retry a few times, then show the server error, skip the
  file (or offer "Retry / Skip / Stop") and continue.
- Persist the queue pointer so a reload can continue (BC-3).
- On nonce expiry: refresh the nonce or tell the user to reload, and stop
  cleanly instead of hanging.
- Make the JS timeout configurable and longer for conversion requests.

**Tests**

- Extract the response handling into a pure function and add JS tests. The repo
  has no JS test runner today, so this may need a small `node --test` setup
  (no build step) or a PHP-side test only for the JSON envelope.
- PHP: the AJAX endpoints should always return a JSON envelope, even on
  failure (assert on a wp_die-free error path once refactored).

---

## BC-3 — No persisted progress; "already converted" can be wrong

**Priority: P1**
**Symptoms:** after stopping/reloading, the same files are listed again; file
count never drops; bulk convert "does not continue after 80%"; replace-extension
setting appears ignored; umlauts/non-UTF-8 names are converted forever.

**Evidence**

- GitHub: #232 (listing ignores destination options), #501 (special characters
  cause the same files to be found again), #649 (reconvert option), #584 / #612
  (paths / multisite variants).
- Forum:
  - [Bulk convert doesn't work use replace setting](https://wordpress.org/support/topic/bulk-convert-doesnt-work-use-replace-setting/) (Nov 2023)
  - [bulk convert does not continue after 80 % are already converted](https://wordpress.org/support/topic/bulk-convert-does-not-continue-after-80-are-already-converted/) (Aug 2021)
  - [File count bulk convert is incorrect](https://wordpress.org/support/topic/file-count-bulk-convert-is-incorrect/) (May 2019)
  - [Bulk Convert don't keep allready converted](https://wordpress.org/support/topic/bulk-convert-dont-keep-allready-converted/) (May 2019; fixed in 0.13.1 at the time)
  - [Bulk convesion not working properly](https://wordpress.org/support/topic/bulk-convesion-not-working-properly/) (Apr 2019)
  - [Multisite: Not all images being converted to webP](https://wordpress.org/support/topic/multisite-not-all-images-being-converted-to-webp/) (Aug 2021)
  - [Some uploads folders and files missed during convert](https://wordpress.org/support/topic/some-uploads-folders-and-files-missed-during-convert/) (Jul 2021)

**Why it happens**

- The queue lives only in the browser tab. Closing it loses everything; the
  next run rescans from zero.
- The "converted?" check is `file_exists($destination)` where `$destination` is
  computed by `ConvertHelperIndependent::getDestination()`
  (`BulkConvert.php:140-149`). Any mismatch between that calculation and where
  the file was actually written makes the file look unconverted forever.
- There are three copies of the destination logic
  (`ConvertHelperIndependent`, `Destination`, `Paths`) and two different notions
  of when doc-root may be used: `BulkConvert`/`Convert` additionally require
  `Paths::canUseDocRootForStructuringCacheDir()` (`BulkConvert.php:18`,
  `Convert.php:31`), while `DestinationOptions::createFromConfig()` takes
  `destination-structure == 'doc-root'` at face value
  (`DestinationOptions.php:35`).
- Mingled detection is a raw `strpos($source, $uploadDirAbs) === 0`
  (`ConvertHelperIndependent.php:34`), which breaks when one side is resolved
  and the other is not (symlinked uploads/content, #335, #584).
- Non-UTF-8 filenames are converted to UTF-8 for the JSON list; the converted
  path sent back no longer matches the on-disk name, so the destination check
  keeps failing (#501).

**Direction**

- Persist the job (option row or custom table): queue, pointer, config
  fingerprint, failures. Resume from there; offer "start over".
- Collapse to one destination calculation used by list, convert, realizer and
  File Manager; add a matrix test.
- Normalize/realpath consistently before the mingled/root comparisons.
- Keep the raw filename alongside the JSON-safe display name so conversion
  targets the real file.
- Add an explicit reconvert mode (#649).

**Tests**

- Destination matrix test: same source/config must give the same destination
  from every implementation, including mingled/set/append, uploads/themes,
  doc-root available/unavailable, and UTF-8 names.
- Listing test: a file with an existing destination is not listed; after
  toggling extension mode the expectation flips.
- A resume test once the job store exists (pure state machine, no WP needed).

---

## BC-4 — A single image can kill the request (timeout / memory / PHP-FPM)

**Priority: P1**
**Symptoms:** stuck on one image; PHP fatal "Allowed memory size exhausted";
"Maximum execution time exceeded"; PHP-FPM child terminated and site down;
CPU pegged.

**Evidence**

- GitHub: #316 (stuck on a file, `.webp.lossy.webp` left behind; author suspected
  memory/timeout), #592 (max execution time during `wp webp-express convert`),
  #607 (PHP-FPM crash during bulk/convert-on-upload), #603 (low-memory forced),
  #553 (exec disabled fatal).
- Forum:
  - [Bulk Convert maxxed out the CPU](https://wordpress.org/support/topic/bulk-convert-maxxed-out-the-cpu/) (Jun 2026)
  - [Stuck](https://wordpress.org/support/topic/stuck-15/) (Aug 2022)
  - [HP Fatal error: Allowed memory size of xxxxxx bytes exhausted](https://wordpress.org/support/topic/hp-fatal-error-allowed-memory-size-of-xxxxxx-bytes-exhausted/) (Nov 2019, >7 MB uploads)
  - [bug in bulk convert](https://wordpress.org/support/topic/bug-in-bulk-convert/) (Nov 2019; memory limit fix)
  - [Error on Bulk convert](https://wordpress.org/support/topic/error-on-bulk-convert/) (Jun 2023; `escapeshellarg` unavailable)

**Why it happens**

`Convert::convertFile()` runs the full conversion synchronously inside the AJAX
request. Large images and lossless/auto encoding need much more memory than
WebP Express or PHP is configured for. PHP 5.6 cannot catch most fatals, and the
JS then hits BC-2. `low-memory` is on by default for cwebp
(`ConvertersHelper.php:13`) and forced in the File Manager API
(`WCFMApi.php:78`), with no UI to change it (#603).

**Direction**

- Pre-flight the image (file size, dimensions) and skip/limit with a clear
  message instead of dying.
- Raise or make configurable the per-request time limit; expose low-memory.
- Record the in-flight file before converting so the next request can mark it
  failed and continue.
- Consider a shutdown handler that writes a "this file failed" marker the JS
  can read on retry (PHP 5.6-safe).
- Document minimum memory for bulk conversion.

**Tests**

- Unit tests for the pre-flight/limit decision function.
- A listing test that skips files above a configured size/dimension limit.

---

## BC-5 — WP-CLI is the workaround, but it is rough

**Priority: P1**

**Evidence:** #592, #603, #574 (cron example), #610 (single file), #601
(server-side trigger), and the many forum threads where CLI is the only advice
([#576](https://github.com/rosell-dk/webp-express/issues/576),
[WP CLI Support for bulk convert](https://wordpress.org/support/topic/wp-cli-suport-for-bulk-convert/),
[how to trigger bulk upload from server via ssh terminal](https://wordpress.org/support/topic/how-to-trigger-bulk-upload-from-server-via-ssh-terminal/)).

**Why it happens**

The CLI reuses the same unbounded `getList()` and the same conversion loop. It
does not reset the time limit, the low-memory default follows the converter
config, there is no batch/resume, no single-file target, and no documented cron
recipe.

**Direction**

Treat WP-CLI as the supported server-side path until a background job exists:
`set_time_limit(0)`, `--low-memory` / `--no-low-memory`, `--batch-size`,
resume, `convert <file>` as well as a directory, and a cron example in the docs
and in `--help`.

**Tests**

- Extend `tests/unit/CliOptionsTest.php` for the new flags.
- Integration test (`tests/integration/cli-test.php`) for a single-file target.

---

## BC-6 — UI and resource behaviour

**Priority: P1**

**Symptoms:** browser slows to a crawl on thousands of images; CPU maxed;
no ETA/progress; cryptic "Error: error"; failed images show no reason.

**Evidence:** #580 (batch size/settings), #372, #234 (closed: tooltip removed,
proper DOM append), and forum
[Client-side performance issues with bulk convert](https://wordpress.org/support/topic/client-side-performance-issues-with-bulk-convert/),
[Bulk conversion keeps getting slower every request](https://wordpress.org/support/topic/bulk-conversion-keeps-getting-slower-every-request/),
[Bulk Convert maxxed out the CPU](https://wordpress.org/support/topic/bulk-convert-maxxed-out-the-cpu/).

**Why it happens:** every converted file appends DOM nodes forever; each file
is a separate WP bootstrap; there is no delay or batch size; the error text is
deliberately not rendered (`bulk-convert.js:264-267` comments out the escaping
and display).

**Direction:** cap the log (keep last N lines), show progress/ETA, make batch
size and a small delay configurable, surface errors and a safe "view log" link.

**Tests:** JS only (needs the small JS runner discussed in BC-2).

---

## BC-7 — Paths, document root and multisite

**Priority: P1 (already tracked)**

Bulk failures that are really path failures: #584 (bulk + upload conversion,
document root), #612 (multisite destination omits `sites/<id>`), #305, #335,
#344, #585, #614. These belong to the existing "Paths, image roots and sanity
checks" / "Multisite" clusters in [`README.md`](README.md); BC-3 is where they
surface inside Bulk Convert. Do not open a separate bulk issue for each one.

---

## BC-8 — Data-loss reports

**Priority: P0 (investigate and reply, do not assume a bug)**

**Evidence**

- GitHub: #606 (original PNGs deleted), plus these forum reports:
  - [After using Bulk Convert, images of media files are missing/deleted on database](https://wordpress.org/support/topic/after-using-bulk-convert-images-of-media-files-are-missing-deleted-on-database/) (Apr 2023)
  - [I stopped the Bulk Convert process ... pictures no longer appear](https://wordpress.org/support/topic/i-stopped-the-bulk-convert-process-i-did-via-the-web-p-express-plugin-then-i-de/) (Nov 2023)
  - [Bulk Convert Question](https://wordpress.org/support/topic/bulk-convert-question/) (author answered: originals are not changed)

**Why it might happen:** nothing in `BulkConvert` or `Convert` deletes source
files. The plausible contributors are disk exhaustion during conversion, a
destructive "Delete converted files" action (especially when the originals are
themselves `.webp`), or a host-side cleanup. This needs the reporters' details
and log inspection, not a code change yet.

**Direction:** reply with the findings, ask for the conversion log and disk
state, add a regression test that conversion leaves the source untouched, and
make "Delete converted files" clearly warn when it would remove uploaded
`.webp` originals.

---

## Secondary findings from the code reading

Smaller, concrete defects found while tracing the reports. None is proven to
cause a specific report yet, but they are cheap to fix while the area is open.

1. **The extension filter is case-sensitive.** `BulkConvert.php:134` builds
   `#\.(jpe?g|png)$#` without the `i` modifier, so `Photo.JPG` or `image.PNG`
   is silently never listed. This is a plausible contributor to "Some uploads
   folders and files missed during convert". One-character fix plus a test.
2. **`max-depth` lives in the wrong place for non-flattened callers.**
   `defaultListOptions()` puts it under `filter` (`BulkConvert.php:24`), but
   `getListRecursively()` reads it from the top level (`BulkConvert.php:109`,
   `:115`). `WCFMApi::processGetPath()` sets it manually, `processGetTree()`
   does not (`WCFMApi.php:497-511`), so the File Manager tree hits an undefined
   index and stops descending correctly. It is also ignored entirely in
   flattened mode, so it does not protect against very deep trees.
3. **`$converterId` is undefined when `config-overrides` is posted without a
   `converter`.** `Convert.php:276` reads it unconditionally inside that
   branch. A PHP notice here would be printed into the AJAX body and produce
   exactly the JSON parse failure of BC-2.
4. **Error text is deliberately hidden in the bulk UI.**
   `bulk-convert.js:264-267` comments out the escaping and display of the
   server's `data` message, so failures show only "failed".

---

## Prioritized action list

| # | Action | Root cause | Priority |
| --- | --- | --- | --- |
| 1 | Fix the JS error path: single guarded parse, retry, skip, surface error, handle nonce expiry. | BC-2 | **P0** |
| 2 | Paginate the file listing; raise/configure timeout; JSON error envelope. | BC-1 | **P0** |
| 3 | Investigate and answer the data-loss reports; test that sources are never deleted. | BC-8 | **P0** |
| 4 | Guard per-image conversion (pre-flight, time limit, failure marker, low-memory option). | BC-4 | P1 |
| 5 | Persist progress and unify destination calculation. | BC-3 | P1 |
| 6 | Harden WP-CLI (time limit, low-memory flag, batching/resume, single file, cron docs). | BC-5 | P1 |
| 7 | Cap the log, add progress/ETA, batch size/throttle, show errors. | BC-6 | P1 |
| 8 | Fold bulk symptoms into the existing paths/multisite cluster. | BC-7 | P1 |
| 9 | Background/server-side conversion and a queue. | BC-1/3/5 | P2 |
| 10 | Reconvert option, reverse order, exclusions. | BC-3/6 | P2 |

---

## Proposed GitHub issues (drafts, not created)

Each draft references existing issues so the new issue becomes the root-cause
home and the old reports stay as evidence.

### 1. `[Bulk Convert] Listing all files in one request times out on large libraries` (created as #652)

> The bulk converter scans the whole selected scope in a single AJAX request
> (`list_unconverted_files`) and returns one giant JSON list. On large upload
> folders this exceeds the PHP time limit or memory limit and the browser's
> hardcoded 30 s timeout, so bulk convert never starts.
>
> Symptoms: stuck on "Receiving list of files to convert...", "Error: timeout",
> 500 from admin-ajax, or invalid/empty JSON.
>
> Related: #576, #389, #580, #592, #601
>
> Proposed: paginate the scan (cursor + batch), set/raise time limit, make the
> JS timeout configurable, return a JSON error envelope, show a running count.
>
> Forum evidence: <links from BC-1>

### 2. `[Bulk Convert] One failed AJAX request stops the whole run permanently` (created as #651)

> When a conversion request fails (500, timeout, non-JSON body), the JS
> `responseCallback` parses the error object a second time and throws
> (`bulk-convert.js:272` then `:282`). The queue pointer is not advanced and
> nothing is reported. A fully expired nonce also returns `stop: true`, which
> hangs the run silently.
>
> Related: #372, #389, #316
>
> Proposed: one guarded parse, retry with backoff, skip/ask after repeated
> failure, display the server error, refresh or clearly report an expired nonce,
> and persist the pointer so a reload resumes.

### 3. `[Bulk Convert] Persist progress and make "already converted" detection consistent`

> The queue lives only in the browser tab, and the listing can compute a
> different destination than the one actually written (mingled/set/doc-root
> differences, symlinked paths, non-UTF-8 filenames). Files are then converted
> again on every run.
>
> Related: #232, #501, #649, #584, #612, #335
>
> Proposed: persist queue/pointer/config fingerprint; single destination
> implementation for list, convert, realizer and File Manager; normalize paths;
> keep raw filenames for conversion; add reconvert mode.

### 4. `[Bulk Convert] A single large image can fatal the request or crash PHP-FPM`

> Conversion runs synchronously with no per-file guard. Large images or
> lossless/auto encoding exhaust memory or time; PHP-FPM can be killed; the JS
> then dies per issue 2.
>
> Related: #316, #592, #607, #603, #553
>
> Proposed: pre-flight size/dimension checks, configurable time limit,
> low-memory toggle, in-flight failure marker, shutdown-handler marker
> (PHP 5.6-safe), and documentation of memory requirements.

### 5. `[Bulk Convert] Harden WP-CLI as the server-side conversion path`

> WP-CLI is the recommended workaround for large sites, but it inherits the
> unbounded listing, does not reset the time limit, forces low-memory through
> the converter defaults, has no resume/batch size, cannot target a single file,
> and has no cron example.
>
> Related: #592, #603, #574, #610, #601
>
> Proposed: `set_time_limit(0)`, `--low-memory/--no-low-memory`, `--batch-size`,
> resume, `convert <file>`, and a documented cron recipe.

### 6. `[Bulk Convert] UI: cap the log, show progress and errors, allow throttling`

> The log grows without bound, there is no progress/ETA, every file is a full
> WP request with no throttle, and conversion errors are hidden by the UI.
>
> Related: #580, #372, #234
>
> Proposed: keep the last N log lines, progress/ETA, configurable batch size and
> delay, render server error messages, safe "view log" link.

### 7. `[Bulk Convert] Verify the data-loss reports`

> Reports claim images disappeared after bulk conversion (#606 and two forum
> threads). No code path deletes originals; we need to determine whether this is
> disk exhaustion, the delete-converted-files action, or a host cleanup, and
> answer the reporters.
>
> Proposed: gather logs/disk state from reporters, add a regression test that
> conversion never removes the source, and warn before deleting uploaded `.webp`
> originals.

---

## Unit tests

Baseline before changes: `285 tests, 327 assertions, 6 skipped` (PHP 8.4.27,
PHPUnit 9.6.39). After adding `BulkConvertListTest` and
`DestinationConsistencyTest`: `311 tests, 379 assertions, 6 skipped`, all green.

`BulkConvertListTest` pins the listing behaviour in
`BulkConvert::getListRecursively()`:

- recursive discovery, only jpg/png, relative paths
- `only-unconverted` vs `only-converted` using an existing `.webp`
- extension modes: `append` (`a.jpg.webp`) vs `set` (`a.webp`)
- `image-types` bitmask (jpeg only / png only)
- UTF-8 filenames survive as valid JSON input
- a missing root returns an empty list
- non-flattened lazy tree (File Manager): children at one level, then only
  `isEmpty` markers; empty folders are marked empty

`DestinationConsistencyTest` runs a 16-case matrix (mingled/separate ×
append/set × doc-root/image-roots × uploads/themes) asserting that
`ConvertHelperIndependent::getDestination()` and
`Destination::getDestinationPathCorrespondingToSource()` return the same path.
They agree today. The test protects the refactor that should collapse them
into one implementation.

Deliberately **not** written yet (needs the fix or a decision first):

- a test for the case-sensitive extension filter (secondary finding 1)
- a test for the missing `max-depth` in `processGetTree()` (secondary finding 2)
- resume/queue state machine
- JS response-handling tests (no JS runner in the repo)

---

## Appendix A: forum topic map

RC = root cause from this document. "Historical" means the thread indicates it
was fixed in an old version; it is kept for pattern evidence.

| Topic | Date | RC | Note |
| --- | --- | --- | --- |
| [Bulk Convert maxxed out the CPU](https://wordpress.org/support/topic/bulk-convert-maxxed-out-the-cpu/) | 2026-06 | BC-6/BC-4 | CPU pegged; also mentions a PHP 8.3 deprecation |
| [Error: timeout](https://wordpress.org/support/topic/error-timeout-3/) | 2026-07 | BC-1 | JS 30 s timeout despite `max_execution_time=50000` |
| [Bulk Convert Not Working – WebP Express Plugin](https://wordpress.org/support/topic/bulk-convert-not-working-webp-express-plugin/) | 2025-08 | BC-1/BC-2 | Nothing happens after start |
| [Bulk Converter hangs up on a certain image](https://wordpress.org/support/topic/bulk-converter-hangs-up-on-a-certain-image-webp-express-bulk-convert-stopped/) | 2024-11 | BC-2/BC-4 | Provides a remove-the-image workaround |
| [Bulk Converter hangs up on a certain image.](https://wordpress.org/support/topic/bulk-converter-hangs-up-on-a-certain-image/) | 2024-02 | BC-2/BC-4 | |
| [Bulk Error with Nginx Server](https://wordpress.org/support/topic/bulk-error-with-nginx-server/) | 2024-04 | BC-1/BC-7 | 500 from admin-ajax |
| [Plugin keep stopping converting after few files](https://wordpress.org/support/topic/plugin-keep-stopping-converting-after-few-files-recorded-a-video/) | 2024-07 | BC-2 | 11k images, stops every time |
| [how to trigger bulk upload from server via ssh terminal](https://wordpress.org/support/topic/how-to-trigger-bulk-upload-from-server-via-ssh-terminal/) | 2024-01 | BC-5 | Feature: server-side |
| [Bulk convert doesn't work use replace setting](https://wordpress.org/support/topic/bulk-convert-doesnt-work-use-replace-setting/) | 2023-11 | BC-3 | Replace mode ignored |
| [I stopped the Bulk Convert process ... pictures no longer appear](https://wordpress.org/support/topic/i-stopped-the-bulk-convert-process-i-did-via-the-web-p-express-plugin-then-i-de/) | 2023-11 | BC-8 | Unconfirmed |
| [admin-ajax timeout when searching for images to bulk convert](https://wordpress.org/support/topic/admin-ajax-timeout-when-searching-for-images-to-bulk-convert/) | 2023-10 | BC-1 | Timeout raised manually |
| [Error on Bulk convert](https://wordpress.org/support/topic/error-on-bulk-convert/) | 2023-06 | BC-4 | `escapeshellarg` unavailable |
| [Bulk converter– caught SyntaxError: "[object Object]" is not valid JSON](https://wordpress.org/support/topic/bulk-converter-caught-syntaxerror-object-object-is-not-valid-json/) | 2023-05 | BC-2 | Exact double-parse symptom |
| [After using Bulk Convert, images of media files are missing/deleted on database](https://wordpress.org/support/topic/after-using-bulk-convert-images-of-media-files-are-missing-deleted-on-database/) | 2023-04 | BC-8 | Unconfirmed |
| [Bulk conversion timeout](https://wordpress.org/support/topic/bulk-conversion-timeout/) | 2023-03 | BC-1 | |
| [Bulk Image convert timeout error](https://wordpress.org/support/topic/bulk-image-convert-timeout-error/) | 2022-08 | BC-1 | |
| [Stuck](https://wordpress.org/support/topic/stuck-15/) | 2022-08 | BC-2/BC-4 | Conversion stuck on some images |
| [Bulk convert only finds theme files](https://wordpress.org/support/topic/bulk-upload-only-finds-theme-files/) | 2022-07 | BC-1/BC-7 | Uploads not listed |
| [Bulk convert](https://wordpress.org/support/topic/bulk-convert-3/) | 2022-05 | BC-6 | Wants newest-first |
| [TimeOut Error](https://wordpress.org/support/topic/timeout-error-18/) | 2022-04 | BC-1 | |
| [bulk webp conversion](https://wordpress.org/support/topic/bulk-webp-conversion/) | 2022-01 | - | How-to, resolved |
| [what is the "Bulk convert" button for?](https://wordpress.org/support/topic/what-is-the-bulk-convert-button-for/) | 2021-09 | - | Docs/UX |
| [Some Images were not converted during bulk upload](https://wordpress.org/support/topic/some-images-were-not-converted-during-bulk-upload/) | 2021-09 | BC-3 | Count says none left, images still jpg |
| [bulk convert does not continue after 80 % are already converted](https://wordpress.org/support/topic/bulk-convert-does-not-continue-after-80-are-already-converted/) | 2021-08 | BC-1/BC-3 | 56k files |
| [bulk conversion stucked at one picture.](https://wordpress.org/support/topic/bulk-conversion-stucked-at-one-picture/) | 2021-08 | BC-2/BC-4 | Deleted file still retried |
| [Bulk Converting is stopping](https://wordpress.org/support/topic/bulk-converting-is-stopping/) | 2021-06 | BC-2/BC-4 | 3.5k images |
| [Bulk Convert Question](https://wordpress.org/support/topic/bulk-convert-question/) | 2021-06 | - | Answered: originals untouched |
| [WP CLI Support for bulk convert](https://wordpress.org/support/topic/wp-cli-suport-for-bulk-convert/) | 2021-06 | BC-5 | Landed in 0.20.0 |
| [Bulk conversion in Cron](https://wordpress.org/support/topic/bulk-conversion-in-cron/) | 2021-04 | BC-5 | 200k images |
| [Bulk convert gets stuck](https://wordpress.org/support/topic/bulk-convert-gets-stuck/) | 2021-03 | BC-2/BC-4 | 3k images, after a dozen |
| [The ajax call did not return valid JSON, as expected.](https://wordpress.org/support/topic/the-ajax-call-did-not-return-valid-json-as-expected/) | 2021-03 | BC-1 | Output buffer notice corrupts JSON |
| [Problem with bulk covert: None of the converters ... operational](https://wordpress.org/support/topic/problem-with-bulk-covert-none-of-the-converters-in-the-stack-are-operational/) | 2021-02 | BC-4 | Converter environment |
| [Bulk Convert Error: timeout](https://wordpress.org/support/topic/bulk-convert-error-timeout/) | 2020-11 | BC-1 | |
| [REverse order in bulk convert](https://wordpress.org/support/topic/reverse-order-in-bulk-convert/) | 2020-09 | BC-6 | Feature |
| [JPEG Bulk convert stuck](https://wordpress.org/support/topic/jpeg-bulk-convert-struck/) | 2020-08 | BC-1 | Fixed in 0.18.0 per author |
| [Can't bulk convert image](https://wordpress.org/support/topic/cant-bulk-convert-image/) | 2020-08 | BC-1 | JSON encoding of filenames |
| [Bulk convert Error \| An exception was thrown! failed](https://wordpress.org/support/topic/bulk-convert-error-an-exception-was-thrown-failed/) | 2020-07 | BC-4 | |
| [A question about bulk delete/bulk convert webp](https://wordpress.org/support/topic/a-question-about-bulk-delete-bulk-convert-webp/) | 2020-07 | - | UX question |
| [Please Help Bulk Convert Not Working](https://wordpress.org/support/topic/please-help-bulk-convert-not-working/) | 2020-05 | BC-1 | JSON parse error |
| [Bulk convert gets stuck – Unexpected EOF](https://wordpress.org/support/topic/bulk-convert-gets-stuck-unexpected-eof/) | 2020-05 | BC-1 | |
| [Bulk conversion stopping randomly](https://wordpress.org/support/topic/bulk-conversion-stopping-randomly/) | 2020-04 | BC-2/BC-4 | 11k images |
| [Bulk Convert not working](https://wordpress.org/support/topic/bulk-convert-not-working/) | 2020-04 | BC-4 | Failed conversions |
| [Bulk Convert bug with long image](https://wordpress.org/support/topic/bulk-convert-bug-with-long-image/) | 2020-02 | BC-4 | |
| [Bulk Convert \| None of the converters ... operational failed](https://wordpress.org/support/topic/bulk-convert-none-of-the-converters-in-the-stack-are-operational-failed/) | 2020-02 | BC-4 | |
| [bug in bulk convert](https://wordpress.org/support/topic/bug-in-bulk-convert/) | 2019-11 | BC-1/BC-4 | 500, memory limit |
| [Paginated bulk-converter or a bulk-converter via WP-CLI?](https://wordpress.org/support/topic/paginated-bulk-converter-or-a-bulk-converter-via-wp-cli/) | 2019-11 | BC-1/BC-5 | 90k images |
| [Bulk convertion on large site](https://wordpress.org/support/topic/bulk-convertion-on-large-site/) | 2019-09 | BC-1 | 200k images |
| [Bulk Convert Stuck](https://wordpress.org/support/topic/bulk-convert-stuck/) | 2019-07 | BC-1 | Scope workaround |
| [bulk edit do not work](https://wordpress.org/support/topic/bulk-edit-do-not-work/) | 2019-07 | BC-2 | `Unexpected token o` |
| [Bulk convert bug after updating to 0.14.1](https://wordpress.org/support/topic/bulk-convert-bug-after-updating-to-0-14-1/) | 2019-06 | Historical | Fixed 0.14.2 |
| [File count bulk convert is incorrect](https://wordpress.org/support/topic/file-count-bulk-convert-is-incorrect/) | 2019-05 | BC-3 | |
| [Client-side performance issues with bulk convert](https://wordpress.org/support/topic/client-side-performance-issues-with-bulk-convert/) | 2019-05 | BC-6 | Fixed 0.13.1 |
| [Bulk Convert don't keep allready converted](https://wordpress.org/support/topic/bulk-convert-dont-keep-allready-converted/) | 2019-05 | BC-3 | Fixed 0.13.1 at the time |
| [Bulk Convert Freezes](https://wordpress.org/support/topic/bulk-convert-freezes/) | 2019-05 | BC-2 | Fixed 0.13.1 per author |
| [Bulk Processing crashed or stuck in loop](https://wordpress.org/support/topic/bulk-processing-crashed-or-stuck-in-loop/) | 2019-04 | BC-2/BC-3 | Repeats files, claims converted |
| [Bulk conversion keeps getting slower every request](https://wordpress.org/support/topic/bulk-conversion-keeps-getting-slower-every-request/) | 2019-04 | BC-6 | Fixed 0.13.1 (#234) |
| [Bulk convesion not working properly](https://wordpress.org/support/topic/bulk-convesion-not-working-properly/) | 2019-04 | BC-3 | Fixed 0.13.1 |
| [Can't convert 223122 images: browser page stop working](https://wordpress.org/support/topic/cant-convert-223122-images-browser-page-stop-working/) | 2019-04 | BC-1/BC-3 | Restarts from zero |
| [Bulk convert?](https://wordpress.org/support/topic/bulk-convert/) | 2018-10 | - | How-to |

Related non-bulk topics pulled by symptom:

- [Multisite: Not all images being converted to webP](https://wordpress.org/support/topic/multisite-not-all-images-being-converted-to-webp/) (2021-08) - BC-3/BC-7
- [Some uploads folders and files missed during convert](https://wordpress.org/support/topic/some-uploads-folders-and-files-missed-during-convert/) (2021-07) - BC-1/BC-3
- [webp express does not list the images to convert](https://wordpress.org/support/topic/webp-express-does-not-list-the-images-to-convert/) (2020-09) - BC-1 (#445, fixed in 0.18.0)
- [Failure in converting images with Arabic names or symbols](https://wordpress.org/support/topic/failure-in-converting-images-with-arabic-names-or-symbols/) (2020-03) - BC-4/UTF-8
- [HP Fatal error: Allowed memory size ... exhausted](https://wordpress.org/support/topic/hp-fatal-error-allowed-memory-size-of-xxxxxx-bytes-exhausted/) (2019-11) - BC-4
