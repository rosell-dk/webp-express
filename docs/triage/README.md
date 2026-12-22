# Issue triage

GitHub is the source of truth for reports and discussion. This folder is the
maintainer-facing view: what to work on next, which reports belong together, and
what has been deliberately deferred.

- [`open-issues.md`](open-issues.md) — generated snapshot of every open issue and PR.
- [`refresh.ps1`](refresh.ps1) — regenerates the snapshot from the GitHub API.

Last reviewed: **2026-12-12** — 185 open issues, 4 open pull requests.

## How this works

1. Refresh the snapshot:
   `powershell -ExecutionPolicy Bypass -File docs\triage\refresh.ps1`
2. Pick work from P0, then P1. P2 is feature work and only starts when P0/P1 are clear.
3. When an issue closes, remove its row here. When a new hot report arrives, add it.
4. If an issue needs an engineering decision (not just a fix), open a file in
   [`docs/todos/`](../todos/README.md) and link the GitHub issue from both sides.

Rules:

- **Link, don't copy.** Do not paste issue bodies or comment threads here; they go stale.
- **Group by root cause.** Many old reports usually share one fix.
- **Keep stale issues open.** Decision (2026-12-11): old, unconfirmed reports are
  deprioritized to P3, not auto-closed.
- GitHub labels are mostly unused (172 of 186 issues have none). Until that changes,
  this file is the label system.

## Priorities

| Priority | Meaning |
| --- | --- |
| P0 | User-facing correctness/regression or data loss. Fix before the next release. |
| P1 | Confirmed or strongly plausible bug, or a small verified fix. |
| P2 | Feature requests and larger work. Bugs outrank these. |
| P3 | Deferred. Old, unreproduced or superseded. Kept open, not scheduled. |

## P0 — next release

| Issue | Problem | Status |
| --- | --- | --- |
| #635 | `webp-convert`'s `Wpc.php` uses PHP 7 syntax, so opening the File Manager is fatal on PHP 5.6. | Fixed upstream in 2.9.7; vendor update prepared 2026-12-14, closes on push. See [todo 001](../todos/001-php-56-compatibility.md). |
| #626 | JPEG uploads fail until the plugin is deactivated (Jan 2026). | Diagnostic steps sent 2026-12-12; likely upload-time conversion rather than #620. |
| #606 | Report of original PNGs being deleted from the server. | Verified that no code path deletes originals; waiting for the reporter to reply to the findings. |

Closed since the last review: #620 (sanity-check error; fixed across 0.25.11–0.25.13, closed 2026-12-12 as not reproducible on 0.25.18) and #628 (nonce corruption; fixed for 0.25.19).

## P1 — next up, by root cause

### Paths, image roots and sanity checks

These all fail the same check against `DOCUMENT_ROOT`. Treat them as one design
problem, not eight bugs: let the user declare image roots and prefer WordPress
paths over the server's document root.

Analysis and plan: [path-issues.md](path-issues.md). Tracking issue: **#656**,
which aims to clear this whole cluster (and #612/#557 alongside it).
Path-handling mechanics: [../paths.md](../paths.md). Phase 0 (the regression
safety net), Phase 1 (re-anchoring the conversion-time checks at image
roots) and Phase 2 (verifying and pinning the #335 fallback) have landed;
#344, #584, #585, #614, #299, #305, #335 and #658 are closed. The original
cluster is fully cleared - what remains of the plan is preventive work
(drift recovery, phase 3), the multisite convention (#612, phase 4),
Windows polish (#557, phase 5) and the move-resilient-rules investigation
(phase 6).

- **image-root drift** (no issue - preventive, phase 3 of the plan: a
  periodic cron check discovers that the platform configuration changed
  since the config was saved, and the config and `.htaccess` rules are
  regenerated automatically)

### Multisite

- **#612** `Convert::getDestination` omits `sites/<id>` (concrete diagnosis)
- **#593** only the last-saved site works; a bool reaches the sanity check
- **#478** stale `.htaccess` files left in subsite upload folders

### PHP 8 and logging

- **#553** `exec()` disabled on PHP 8 leads to a fatal error
- **#596** PHP 8.2 deprecation warning in Alter HTML
- **#579** undefined `$config` in `LogPurge.php:95` (verified)
- **#531** `simple_html_dom` notice flood (also #223)
- **#630** unprefixed global constants can collide with other plugins
- **#591** deprecated DOM mutation events in the front-end script

### Rewrite lifecycle

- **#358** rules are not removed on deactivation
- **#404** rewrite rules from a parent `.htaccess` are ignored
- **#447** `Header append` when the server disallows it produces a 500
- **#152** redirect-to-existing-webp answers with a 301 to the same location
- **#563** "bad flag delimiters" — same failure class as #634; verify whether 16ed1f9 also covers it

### Filenames and URLs

- **#430** an `&` in a filename breaks `webp-on-demand.php`
- **#501** umlauts make Bulk Convert find the same files forever
- **#557** Windows path separator handling (XAMPP)
- **#602** `image.jpg` and `image.png` overwrite each other's `.webp` with `mingled` + `set` (verified)
- **#416** converted image downloads with the wrong extension when redirecting

### Bulk Convert robustness

Grouped analysis of the GitHub and WordPress.org reports: [bulk-convert.md](bulk-convert.md).

- **#316** stuck on large files
- **#576** timeout on large libraries
- **#592** maximum execution time exceeded
- **#607** PHP-FPM crash during bulk conversion
- **#603** `low-memory` forced when using WP-CLI
- **#389** 500 from `admin-ajax.php`
- **#372** JS error in the Bulk Convert UI
- **#232** resume ignores destination options

### Alter HTML

- **#428** `<picture>` elements are not handled (bug)
- **#354** large HTML exceeds the `simple_html_dom` limit
- **#480** PageSpeed does not recognize the generated `<picture>` (likely #428)

### Small fixes to confirm

- **#384** missing file returns 200 instead of 404
- **#385** `error_log()` fills the NGINX error log
- **#568** renamed media is not removed from the WebP cache
- **#485** SVG output broken after enabling the plugin
- **#558** conflict with redirect plugins

## P2 — features and larger work

### Format support

- **#432** AVIF support (14 reactions — clear demand)
- **#62** GIF support
- **#294** JPEG 2000 for Safari (largely obsolete; Safari supports WebP now)
- **#46** JPEG XL / client hints
- **#588** / **#403** convert from the full-size master image
- **#224** skip conversions that do not reduce size
- **#455** native JPEG/PNG compression

### Workflow

- **#238** exclude images and folders
- **#637** ignore images in `node_modules` (concrete case of #238; the shared bulk scanner has no folder exclusions — analysis posted 2026-12-14)
- **#219** choose the scope (uploads / themes / all of `wp-content`)
- **#308** / **#475** / **#580** background conversion and larger batches
- **#517** / **#573** delete originals (risky; document or wontfix)
- **#601** trigger Bulk Convert from the server
- **#610** convert a single file via CLI
- **#420** / **#559** programmatic API for the WebP URL
- **#486** action after an image/crop size changes
- **#608** custom-field thumbnails

### Alter HTML and delivery

- **#351** / **#352** / **#354** configurable `MAX_FILE_SIZE` and warnings
- **#473** configurable CORS policy
- **#197** / **#262** `Vary` header handling
- **#144** / **#145** cache-control / stale-while-revalidate options
- **#383** redirects independent of the server name

### CDN and caching

- **#161** WP Offload / S3 / CloudFront (32 comments)
- **#341** / **#342** diagnose CDN issues
- **#479** outdated Cache Enabler information
- **#615** Alter HTML + S3: `realpath`/`file_exists` slowness
- **#409** Redis incompatibility
- **#493** Bunny CDN + WP Super Cache

### Diagnostics and UX

- **#15** / **#16** / **#28** / **#192** / **#260** / **#332** / **#350** / **#441** test and capability buttons
- **#544** / **#545** scheduled health check and warning
- **#106** / **#107** quality and converter messaging
- **#113** report a missing `vendor/` directory
- **#120** allow `?debug`
- **#380** detect a missing `image/webp` MIME type

### Documentation

- **#572** / **#575** / **#586** / **#488** NGINX and proxy setups
- **#449** Bitnami
- **#128** ATS CDN

### Architectural — needs a decision

- **#283** move configuration from `config.json` to the database (15 comments)
- **#132** option not to store generated WebP files
- **#481** configurable webp-express cache directory (Pantheon)
- **#578** serve WebP without capability checks (support is ~95%)

## P3 — deferred, kept open

Decision: old or unconfirmed reports stay open but are not scheduled. This is
deliberate — there is no auto-closing.

Criteria: older than roughly two years, no reproduction in the thread, and not
part of a cluster above. Typical examples:

- support/how-to threads answered elsewhere: #157, #160, #174, #193, #233, #241,
  #284, #306, #421, #462, #466, #474, #483
- superseded by later versions or platforms: #218 (Firefox 66),
  #408 / #412 (old option migrations), #418 (PHP 7.4)
- one-off environment reports: #156, #201, #220, #324, #329, #359, #391, #407,
  #417, #555, #589
- already reported solved: #396 (safe to close whenever you want)

## Pull requests

- **#623** README update — review and merge.
- **#629** filter `get_site_icon_url` to stop Google skipping the favicon — small feature.
- **#609** include `href` in the Alter HTML attribute search — small change.
- **#427** custom content-filter hooks — stale since 2020; adopt or close.
