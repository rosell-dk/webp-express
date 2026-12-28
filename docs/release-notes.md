# 0.26.0 (upcoming)

## Major changes

* Bugfix: Converting (bulk, upload, CLI and File Manager) no longer fails with "path is outside document root" on servers where the document root does not match the WordPress installation - it can be misconfigured, the site can be set up with an Apache "Alias" directive, or the release directory can be symlinked. The sanity checks that guard conversions are now anchored at the image roots (uploads, themes, plugins, wp-content, index) and the cache root rather than at the document root, which only added failure modes. The nginx "webp realizer" flow is covered as well. This also resolves the request to bypass the document-root check, without needing any bypass option (#344, #584, #585, #614, #299). Thanks to idocme, monoflopp, asimongm and annpocoyo for reporting
* New: WebP Express now discovers changes in the platform configuration by itself: a daily cron check compares the environment with the one recorded when the settings were last saved (document root, image roots), and when things have drifted - the site was moved, wp-content or the uploads folder was relocated, the document root was reconfigured - the configuration and the .htaccess rules are regenerated automatically. A notice on the settings page reports what was detected, and what to do in the rare case that the automatic regeneration could not complete (#659)
* Bugfix: On multisite installs, converting an image uploaded to a sub-site stored the WebP at a location that the .htaccess delivery rules never looked at - every first delivery went through the PHP converter, and deleting the original missed the WebP that was actually served, leaving orphaned files behind. With per-site plugin activation, same-named uploads on different sub-sites could also overwrite each other's WebP. The uploads folder is now always treated as the main site's uploads folder, so a sub-site's WebPs land in a sites/<id> subfolder of the cache and conversion, delivery and deletion agree again. On multisite, the configuration and .htaccess rules are regenerated once after updating, and any stale rules left in sub-site uploads folders are removed (#612). Thanks to tcharbonnier-gp-aviva for reporting
* Gd converter now supports lossless encoding on PHP 8.1+ (and falls back to lossy, with a warning, instead of failing when lossless is not supported)

## Other changes

* Bugfix: On Windows installs (for example XAMPP), converting could fail with "Path of source is not within a valid image root" when an image path and the uploads folder used different path separators (backslashes vs forward slashes). Path comparisons now handle mixed separators, image-root matching now requires a proper path-separator boundary (so a folder merely sharing a name prefix with the uploads folder, such as "uploads-private", is no longer mistaken for being inside it), and a document root ending in a backslash no longer produces a doubled separator in the generated rules (#557). Thanks to dartrax for reporting
* Internal: Added a LiteSpeed test environment (LiteSpeed Web Server with PHP 8.3, port 8083) so behaviour can also be verified under LiteSpeed's rewrite engine - the server most shared hosts run - ahead of the planned move-resilient rules work (phase 6). The Apache development environment was renamed from `dev` to `apache` in the same step (#662)
* Internal: Added a complete multisite test matrix: eight Docker environments covering subdirectory/subdomain installs, network/per-site plugin activation and both destination structures, each with an automated scenario verification that reproduced the multisite path problems (#612) in a measurable way - the fix for them is verified against these scenarios. The existing Docker environments were renamed to shorter, aspect-focused names (dev, release-test, nginx) (#660)
* Bugfix: On nginx, a request for a webp at the location of a non-uploads image - an URL shape that the plugin itself never produces - made the "webp realizer" convert it and store the webp right next to the original. Mingling only applies to the uploads folder, so such requests are now answered with a 404 instead (#658)
* Improvement: The help for the "Destination structure" option now explains the resilience difference between the two options: "Image roots" does not depend on the document root at all, while "Document root" (when it can be used) survives a whole-site move better
* Bugfix: Existing WebP images can now be served directly by the generated .htaccess rules when the server's document root ends in a slash. The fix also repairs the rules in the site root on such servers. The .htaccess files must be regenerated to get the fix - use "Save settings and force new .htaccess rules" (#654). Thanks to timohubois for reporting
* Bugfix: Bulk Convert no longer stops permanently when a single conversion request fails (server error, timeout or a non-JSON response). It retries a few times, then skips the file and continues, showing the server error. An expired security nonce now stops the run with a clear message instead of hanging silently (#651)
* Added new "auto-limit-headroom" option for a less aggressive auto-limitter. If you want to keep previous behaviour, set auto-limit-headroom to 0
* Documentation: Removed the outdated claim that the ewww cloud converter only costs a one dollar start-up fee from the plugin description, the welcome screen and the ewww converter help text and added a source guard against it returning. EWWW no longer offers that pricing, so it is now described as a paid service linking to its plans page for current pricing, without stating a price that will go stale again (#661, originally reported in #557). Thanks to dartrax for reporting
* New notification after updating: when Gd can encode lossless WebP on your system, WebP Express suggests enabling PNG conversion (if you only convert JPEGs) or reconverting existing PNGs (if Gd is first in the converter stack). The notification can be dismissed

# 0.25.19

* Bugfix: PHP 5.6 compatibility — removed a spaceship operator (PHP 7.0 syntax) in WodConfigLoader (#633)
* Bugfix: Unescaped spaces in .htaccess files could cause "bad flag delimiters" errors (#634). Thanks to homepagehelden for the detailed report on the WordPress.org support forum
* Bugfix: Admin AJAX nonce corruption caused by JSON_NUMERIC_CHECK (#628). Thanks to noam8080 for reporting
* Bugfix: Undefined variables in LogPurge (#579). Thanks to Mte90 (Daniele Scasciafratte) for reporting
* Bugfix: Opening the File Manager was fatal on PHP 5.6 — fixed by the bundled webp-convert 2.9.7 update (see section below) (#635)
* Bugfix: The bulk dummy-files task could fatal on PHP 5.6 (PHP 7.3 trailing commas in function calls) (#639)
* Bugfix: Deprecated utf8_encode() logged a warning on every AJAX convert request on PHP 8.2+, and non-ASCII UTF-8 strings in conversion results were double-encoded (mojibake). Replaced with the extension-free, PHP 5.6-safe Utf8Util (#642)
* Security: Updated composer/installers to 2.4.0 due to a path-traversal advisory (GHSA-cq4x-wmwc-7frq). Build-time tooling only — no runtime impact (#638)
* Improvement: Warn admins when direct access to the plugin's converter scripts is blocked by a security plugin/server rule (e.g. Kadence/Solid Security "Disable PHP in Plugins"), with guidance on how to fix it (#421). Thanks to Marcos Berghahn (marcosberghahn) for the original report and investigation, and to mmmartin for reporting the Kadence Security variant

## Bundled webp-convert updated to 2.9.8

webp-convert is bundled in `vendor/`, so its changes ship with this release.
Highlights from the [2.9.7 upstream release notes](https://github.com/rosell-dk/webp-convert/releases/tag/2.9.7):

* Security: Replaced all bundled cwebp binaries with 1.6.0 builds, removing builds affected by CVE-2023-4863 and CVE-2023-1999. New binaries: Windows x64, Linux x86-64 (statically linked — no GLIBC_2.29 dependency), macOS x86-64 and macOS arm64. Note: the old 0.6–1.2 fallbacks and the FreeBSD/Solaris binaries were removed and are not replaced; on those platforms the converter falls back to a system cwebp. Thanks to wynot for reporting the flagged files on the WebP Express support forum
* Security: Hardened the WPC converter's `require-public-ip` option — the connection is pinned to the checked IP (DNS-rebinding protection), the public-IP check rejects more non-routable ranges, and it fails closed when pinning is not possible. Thanks to ShaiMagal (Dominik Shaim Ulrich)
* Bugfix: PHP 5.6 parse error in the WPC converter — the File Manager fatal tracked in #635.
* Bugfix: Race condition in destination-folder creation — concurrent requests creating the same folder no longer fail. Thanks to AlexeyKosov
* Bugfix: Encoding-auto temp file race — concurrent conversions of the same destination no longer interfere. Removes the reported `filesize()`/`rename()` warnings and the failed conversions that followed them.
* Bugfix: The warning logger is now restored even when a conversion throws. Thanks to GityaMan (Vladimir Dusheyko)

Highlights from the [2.9.8 upstream release notes](https://github.com/rosell-dk/webp-convert/releases/tag/2.9.8):

* Self-heal non-executable bundled binaries. Before executing a supplied cwebp binary, the converter now checks is_executable() and, if the exec bit was lost (Composer zip extraction, copies made on Windows, FTP uploads), repairs it with a best-effort chmod to 0755