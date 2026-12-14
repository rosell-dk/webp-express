# 0.25.19 (upcoming)

* Bugfix: PHP 5.6 compatibility — removed a spaceship operator (PHP 7.0 syntax) in WodConfigLoader (#633)
* Bugfix: Unescaped spaces in .htaccess files could cause "bad flag delimiters" errors (#634)
* Bugfix: Admin AJAX nonce corruption caused by JSON_NUMERIC_CHECK (#628)
* Bugfix: Undefined variables in LogPurge (#579)
* Bugfix: Opening the File Manager was fatal on PHP 5.6. Updated webp-convert to 2.9.7, which removes the PHP 7-only syntax from Wpc.php and ships cwebp 1.6.0 binaries replacing the old bundled set (#635)
* Bugfix: The bulk dummy-files task could fatal on PHP 5.6 (PHP 7.3 trailing commas in function calls) (#639)
* Security: Updated composer/installers to 2.4.0 due to a path-traversal advisory (GHSA-cq4x-wmwc-7frq). Build-time tooling only — no runtime impact (#638)
