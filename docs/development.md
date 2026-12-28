## Updating the vendor dir:

1. Run `composer update` in the root (plugin root).
2. Run `composer dump-autoload -o`
(for some reason, `vendor/composer/autoload_classmap.php` looses all its mappings on composer update). It also looses them on a `composer dump-autoload` (without the -o option).
It actually seems that the mappings are not needed. It seems to work fine when I alter autoload_real to not use the static loader. But well, I'm reluctant to change anything that works.

3. Remove unneeded files:

- Open bash
- cd into the folder

```console
rm -r vendor/rosell-dk/webp-convert/docs
rm -r vendor/rosell-dk/webp-convert/src/Helpers/*.txt
rm composer.lock
rmdir vendor/bin
```

4. Restore the executable bit on the bundled binaries (issue #641).
   Composer extracts dist zips without unix permissions, and Windows has no
   exec bit at all, so a vendor update done on Windows commits the binaries
   as 100644. Both publishing channels depend on the git mode: GitHub release
   zips are generated from git, and `scripts/sync-to-svn.ps1` maps it to
   `svn:executable` for WordPress.org.

```powershell
git ls-files -- 'vendor/rosell-dk/webp-convert/src/Convert/Converters/Binaries/*' | ForEach-Object { git update-index --chmod=+x $_ }
```

   `composer test` guards this (BundledBinariesExecutableTest), and the sync
   script refuses to publish if the bit is missing.

5. Commit on git


## Switching between development / production
The vendor folder is part of the repo.
But we dont want dev packages to be

The solution to this problem is to change the vendor dir to "vendor-dev" when developing:

```powershell
$env:COMPOSER_VENDOR_DIR = "vendor-dev"
composer install
Remove-Item Env:COMPOSER_VENDOR_DIR
```

And when switching back, do:
```powershell
composer install --no-dev --optimize-autoloader
```

## Docker test environments

`docker/` contains ready-made WordPress environments, named after the aspect
each one focuses on: `apache` (Apache + PHP 8.3, the plugin bind-mounted),
`release-test` (Apache, for testing the plugin as a zip), `nginx` (nginx +
PHP-FPM, the nginx rewrite rules), `litespeed` (LiteSpeed Web Server +
LiteSpeed PHP, its `.htaccess` handling) and the eight `multisite-*` scenario
environments from the #612 analysis. They need only Docker Desktop, and the
bind-mounted ones mount this repository as the plugin, so edits are live.

```powershell
cd docker\apache
Copy-Item .env.example .env    # first time only
docker compose up -d
```

Open http://localhost:8080 (release-test is on 8081, nginx on 8082, litespeed
on 8083, the multisite scenarios on 8090-8097). Each environment also has an
on-demand WP-CLI service, useful for testing the CLI:

```powershell
docker compose run --rm cli wp webp-express convert --help
```

See [../docker/README.md](../docker/README.md) for details, ports and reset
commands.

The CLI itself can be integration-tested against the Apache dev environment
(it must be running, with WordPress installed):

```powershell
php tests/integration/cli-test.php
```

That runs `tests/integration/cli-test.php`, which exercises the real
`wp webp-express` commands (command registration, help, option parsing, the
error path for invalid values, a conversion in a throwaway uploads folder and
`flushwebp`). The flush deletes the dev installation's generated webp files;
they are regenerated on demand.

## Getting the master branch of webp-convert (ie part of testing a webp-convert before webp-convert release)

```
composer require "rosell-dk/webp-convert:dev-master as 2.10.1" -W
composer update --no-dev
git checkout composer.json
```

The last line reverts the changed composer.json immediately, in order not to accidently commit a require that is only intended for testing

## Running unit tests
1. Switch to dev (see previous section)
2. ```composer test```

### JavaScript unit tests

The Bulk Convert response handling lives in
`lib/options/js/bulk-convert-response.js`, a plain browser script that is also
`require()`-able from Node. Its tests use Node's built-in test runner, so there
is nothing to install and no build step (Node 18+):

```powershell
composer test-js
# or directly:
node --test "tests/js/*.test.js"
```

## PHP 5.6 compatibility checks

The runtime tree (plugin root, `lib/`, `wod/`, `wod2/`, `web-service/` and the
committed `vendor/`) must parse and run on PHP 5.6 (todo 001). Three layers
(`composer ci` runs the first two plus `composer validate`):

1. `composer test` includes `tests/unit/Php56CompatibilityTest.php`, a
   source-token guard against PHP 7+ syntax (ported from webp-convert).
2. `composer phpcompat` runs PHPCS + PHPCompatibility (`phpcs.xml.dist`,
   testVersion 5.6) over the same tree. Deeper: also catches new functions,
   constants and trailing commas in function calls. Build-time-only
   `vendor/composer/installers` is excluded (never loaded on the host).
3. Authoritative check: lint with a real PHP 5.6 (requires Docker Desktop
   running). Only errors are printed; `LINT-DONE` with nothing above it means
   the tree is clean:

```powershell
docker run --rm -v "${PWD}:/app" -w /app php:5.6-cli sh -c 'find webp-express.php lib wod wod2 web-service vendor -name \"*.php\" -not -path \"*/composer/installers/*\" -exec php -l {} \; 2>&1 | grep -v \"No syntax errors detected\"; echo LINT-DONE'
```


## Copying WCFM

The File Manager front end lives in the separate
[webp-convert-filemanager](https://github.com/rosell-dk/webp-convert-filemanager)
repository and is embedded from `lib/wcfm/`. `scripts/copy-wcfm.ps1` copies a
Vite build into the plugin and updates the hashed references in
`lib/classes/WCFMPage.php`.

Prerequisites: a built file manager (`pnpm build`; Vite writes to `dist/`) and
PowerShell. By default the script looks for a sibling checkout at
`..\webp-convert-filemanager\dist`.

```powershell
# Dry run: show what would be copied, removed and updated
.\scripts\copy-wcfm.ps1

# Copy the current build and update WCFMPage.php
.\scripts\copy-wcfm.ps1 -Apply

# Build first (pnpm build), then copy
.\scripts\copy-wcfm.ps1 -Build -Apply

# Use another checkout or output folder
.\scripts\copy-wcfm.ps1 -BuildPath C:\code\webp-convert-filemanager\dist -Apply
```

What the script does:

- copies `index*.js`, `index*.css` and, when present, `vendor*.js` from
  `<BuildPath>\assets` into `lib/wcfm/`;
- removes stale hashed bundles, but keeps the hand-written `wcfm-options.js`;
- rewrites the `index*.js` / `index*.css` references in `WCFMPage.php`;
- aborts when the build folder is missing, when there is not exactly one index
  JS/CSS, or when a bundle imports a chunk that would not be copied.

`dist/index.html` and the favicon are not copied: WebP Express enqueues the
bundles directly from `WCFMPage.php`. Review and commit the result together:

```powershell
git status --short -- lib/wcfm lib/classes/WCFMPage.php
git diff -- lib/classes/WCFMPage.php
```

### Legacy: syncing webp-convert source into vendor

The old Linux helper also had a `rsync-wc` mode for mirroring a webp-convert
checkout into `vendor/`. That is unrelated to WCFM and still Linux-only:

```bash
rsync -avh --size-only --exclude '.git' --exclude '.github' --exclude='composer.lock' --exclude='scripts' --exclude='vendor/rosell-dk/webp-convert/.git' --exclude='.gitignore' "$WC_PATH/src/" "$WE_PATH/vendor/rosell-dk/webp-convert/src" --delete
```

Restore the committed vendor folder afterwards (`git checkout -- vendor/`) if it
was only used for testing.

# Instruction for installing development version, for non-developers :)

To install the development version:
1) Go to https://wordpress.org/plugins/webp-express/advanced/
2) Find the place where it says “Please select a specific version to download”
3) Click “Download”
4) Browse to /wp-admin/plugin-install.php (ie by going to the the Plugins page and clicking “Add new” button in the top)
5) Click “Upload plugin” (button found in the top)
6) The rest is easy
