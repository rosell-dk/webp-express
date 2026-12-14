# 0.25.19 (upcoming)

* Bugfix: PHP 5.6 compatibility — removed a spaceship operator (PHP 7.0 syntax) in WodConfigLoader (#633)
* Bugfix: Unescaped spaces in .htaccess files could cause "bad flag delimiters" errors (#634)
* Bugfix: Admin AJAX nonce corruption caused by JSON_NUMERIC_CHECK (#628)
* Bugfix: Undefined variables in LogPurge (#579)
* Bugfix: Opening the File Manager was fatal on PHP 5.6 — fixed by the bundled webp-convert 2.9.7 update (see section below) (#635)
* Bugfix: The bulk dummy-files task could fatal on PHP 5.6 (PHP 7.3 trailing commas in function calls) (#639)
* Security: Updated composer/installers to 2.4.0 due to a path-traversal advisory (GHSA-cq4x-wmwc-7frq). Build-time tooling only — no runtime impact (#638)
* Improvement: Warn admins when direct access to the plugin's converter scripts is blocked by a security plugin/server rule (e.g. Kadence/Solid Security "Disable PHP in Plugins"), with guidance on how to fix it (#421)

## Bundled webp-convert updated to 2.9.7

webp-convert is bundled in `vendor/`, so its changes ship with this release.
Highlights from the [upstream release notes](https://github.com/rosell-dk/webp-convert/releases/tag/2.9.7):

* Security: Replaced all bundled cwebp binaries with 1.6.0 builds, removing builds affected by CVE-2023-4863 and CVE-2023-1999. New binaries: Windows x64, Linux x86-64 (statically linked — no GLIBC_2.29 dependency), macOS x86-64 and macOS arm64. Note: the old 0.6–1.2 fallbacks and the FreeBSD/Solaris binaries were removed and are not replaced; on those platforms the converter falls back to a system cwebp.
* Security: Hardened the WPC converter's `require-public-ip` option — the connection is pinned to the checked IP (DNS-rebinding protection), the public-IP check rejects more non-routable ranges, and it fails closed when pinning is not possible.
* Bugfix: PHP 5.6 parse error in the WPC converter — the File Manager fatal tracked in #635.
* Bugfix: Race condition in destination-folder creation — concurrent requests creating the same folder no longer fail.
* Bugfix: Encoding-auto temp file race — concurrent conversions of the same destination no longer interfere. Removes the reported `filesize()`/`rename()` warnings and the failed conversions that followed them.
* Bugfix: The warning logger is now restored even when a conversion throws.
