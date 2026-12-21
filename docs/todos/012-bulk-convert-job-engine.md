# 012 — Bulk Convert job engine (pagination, resume, reconvert)

**Priority:** P0
**Status:** decided
**Type:** code
**Opened:** 2026-12-20
**GitHub:** BC-1 root cause issue (see `docs/triage/bulk-convert.md`)

## Problem

Bulk Convert lists the whole selected library in one AJAX request
(`BulkConvert::processAjaxListUnconvertedFiles()`), keeps the entire list in
the browser tab, and then converts one file per request with no retry, no
checkpoint and no per-file protection. On large libraries the listing times
out, returns a 500 or invalid JSON before conversion even starts (BC-1 in
[`docs/triage/bulk-convert.md`](../triage/bulk-convert.md)). Progress lives
only in the tab, so a reload starts over (BC-3), and the UI is jQuery +
Thickbox with an unbounded log (BC-6).

BC-2 (a failed request killing the run) was fixed in #651. That fix should
survive this rework; its response classifier and Node tests are the starting
point.

## Decision

Replace the browser-held list with a **server-owned job** driven by a **tick
endpoint**. The browser (or WP-CLI) asks for the next bounded piece of work;
the server scans, converts, checkpoints and answers. The same engine serves
Bulk Convert, Bulk Reconvert and WP-CLI.

### The cursor: a DFS stack

The cursor is the current descent path, not a frontier of sibling
directories. Each frame is a directory plus an offset (entries already
consumed in it):

```php
[
    'rootIndex' => 1,
    'stack' => [
        ['dir' => '.',       'offset' => 41],
        ['dir' => '2024',    'offset' => 0],
        ['dir' => '2024/01', 'offset' => 117],
    ],
]
```

- The top frame is scanned. A subdirectory is pushed; the parent's offset is
  incremented first, so after the child is popped the parent continues at the
  sibling.
- Siblings are never on the stack at the same time. Stack size is the tree
  depth (typically 5–20 frames), so the whole cursor is small.
- On each tick the top directory is reopened and `FilesystemIterator::seek()`
  repositions to the offset. No iterator has to stay open between requests.
- Two budgets bound a tick: **max matched files** and **max entries
  examined** (so a folder of already-converted files cannot grind a request).
- Order is filesystem order, not sorted. If the tree changes mid-run a file
  can be seen twice or missed once; duplicates are harmless (the destination
  check skips them) and missed files are picked up next run. Sorting huge
  directories is not worth it.

### The tick

`POST admin-ajax.php?action=webpexpress_bulk_job&command=tick` (nonce + job token):

1. Load the job state.
2. If a crash marker from a previous tick exists, record that file as failed
   and continue past it.
3. Scan a conversion batch from the conversion cursor.
4. Convert the found files until the conversion time budget is hit
   (default ~20 s), writing an in-flight marker before each file and removing
   it after.
5. Checkpoint the cursor, counters, sizes and capped failure list.
6. Return a JSON envelope: `{status, done, stats, results[], newNonce}`.

The same walk also tallies the library (images, how many have a webp, how
many are missing) into the job, so the end-of-run log can report it without a
second pass. A separate count pass is only planned for the background status
view (see below).

Always return JSON, including on errors and nonce expiry (`fatal: true`), so
the BC-2 class of failure cannot come back through the new path.

Because the cursor is only checkpointed per tick, a request that dies midway
is redone from the last checkpoint. That is safe: already-converted files are
skipped by the destination check, and a failed file is retried once.

### Job state

Stored in one non-autoloaded option (`webp-express-bulk-job`) with a random
job token so two tabs cannot write the same job:

```text
id, token, created, updated, status (running|paused|done|stopped),
mode (convert|reconvert), imageTypes, configHash,
cursor, counters {scanned, found, converted, failed, skipped},
sizes {original, webp}, failures[] (capped), lastError
```

A config fingerprint means changing settings mid-job requires a restart.
No custom table in v1; the state is small.

### Bulk Reconvert

Same engine, `mode = reconvert`: every matching image is converted regardless
of whether a destination exists. `imageTypes` (1 jpeg, 2 png, 3 both) is the
existing bitmask. The UI gets a separate **Bulk Reconvert** button with
PNG/JPEG checkboxes, because it is a different intent from "convert what is
missing". WP-CLI's `--reconvert`, `--only-png` and `--only-jpeg` map to the same
two fields.

Important: webp-convert unlinks an existing destination before converting
(`DestinationPreparationTrait::removeExistingDestinationIfExists`). A failed
reconversion must not destroy the old working webp, so the job converts to a
temporary destination and renames over the old file only on success.

### UI

Vanilla JS, no jQuery or Thickbox (the plugin's own `das-popup.js` is already
vanilla). Split into pure state/format helpers (Node-testable), a transport
helper, and a thin DOM renderer. One panel: a headline, a progress bar, a
capped log (last ~200 lines) that fills the remaining height and auto-scrolls,
real error messages, and Pause / Resume / Stop / Start over. Names and messages
are rendered with `textContent`, never `innerHTML`.

## Future: background conversion

The long-term wish is background conversion instead of (or in addition to)
`.htaccess` rules that convert on demand. This job engine is intentionally the
foundation for it:

- `BulkConvertScanner` + `BulkConvertJob` are transport-agnostic. A background
  runner would be another driver of the same tick, not a second converter.
- A background job would be enqueued (e.g. on upload) as a persistent job with
  a low-priority flag, and run from WP-Cron, a loopback request or WP-CLI
  depending on what the host allows. WP-Cron is unreliable on many hosts, so
  the runner must be able to resume and must not assume it runs on time.
- Manual Bulk Convert and background conversion should not fight: a manual
  run takes the job lock and pauses the background job; when it finishes, the
  background job resumes. One lock and one state machine make that explicit.
- The Bulk UI should later show "background conversion: on/off, N pending"
  and a way to pause it, while keeping Bulk Convert for impatient users.
- A background status view needs a count pass (total images, converted,
  missing, sizes) that can span ticks. It was prototyped for the manual dialog
  and removed there, but it is the natural first phase here: count, then
  convert, then rescan after an interval or on upload events.
- What is reused is the engine, not the UI: background conversion has no
  popup, just an option and a small status line.

This is a note for the future, not part of the BC-1 implementation.

## Tasks

- [x] Extract the per-file filter (extension, destination, converted check)
      into one shared method used by `getListRecursively()` and the scanner;
      fix the case-sensitive extension regex and the `max-depth` location.
- [x] `BulkConvertScanner` with DFS cursor + unit tests (every file exactly
      once across batches, entry budget, empty/missing roots, filters,
      multiple roots, max-depth).
- [x] `BulkConvertJob` state machine + unit tests (checkpoint/resume,
      failure list, config fingerprint, reconvert mode).
- [x] Tick endpoint with JSON envelopes, nonce refresh, time budget.
- [ ] Counting scan for the background status view (see Future section).
- [x] Vanilla UI rewrite (+ Node tests for the pure helpers).
- [x] Bulk Reconvert button and PNG/JPEG filters.
- [ ] Crash marker and per-image guards (BC-4): record the in-flight file so a
      fatal is not retried forever.
- [ ] WP-CLI driver on the same engine (`--resume`, time limit, reconvert,
      type filters).
- [ ] Verify the tick endpoint and the popup in the Docker WordPress
      environment, including a batch boundary on a larger library.
- [ ] Update `docs/triage/bulk-convert.md`, release notes and `README.txt`.

## Notes

- Runtime code must stay PHP 5.6-compatible (no `??`, `<=>`, scalar types,
  arrow functions).
- No build step: plain JS, loaded by `enqueue_scripts.php`.
- `getList()` / `getListRecursively()` stay for the File Manager (WCFM) until
  the scanner has proven itself; share the filter logic rather than adding a
  fourth destination implementation.
- The browser never receives raw filesystem paths: non-UTF-8 names are
  converted server-side, which also helps #501.
- Raw paths (pending batch, failures, scan cursor) are stored in the option.
  A non-UTF-8 filename could be rejected by a utf8mb4 `wp_options` column.
  Encode paths before storing them if this shows up in the field.
- The stop-after-batch report was a scanner bug: when resuming from a stored
  cursor, the absolute root was not restored from `rootIndex`, so the frame was
  popped and the job finished after one batch. Fixed and pinned by
  `BulkConvertTickTest` (250 files across several scan batches).
