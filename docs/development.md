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

## Getting the master branch of webp-convert (ie part of testing a webp-convert before webp-convert release)

```
composer require "rosell-dk/webp-convert:dev-master as 2.9.9" -W
composer update
git checkout composer.json
```

The last line reverts the changed composer.json immediately, in order not to accidently commit a require that is only intended for testing

## Running unit tests
1. Switch to dev (see previous section)
2. ```composer test```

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
I created the following script for building WCFM, copying it to webp-express, etc
```
#!/bin/bash

WCFM_PATH=/home/rosell/github/webp-convert-filemanager
WE_PATH=/home/rosell/github/webp-express
WE_PATH_WCFM=$WE_PATH/lib/wcfm
WCFMPage_PATH=/home/rosell/github/webp-express/lib/classes/WCFMPage.php
WC_PATH=/home/rosell/github/webp-convert

copyassets() {
  # remove assets in WebP Express
  rm -f $WE_PATH_WCFM/index*.css
  rm -f $WE_PATH_WCFM/index*.js
  rm -f $WE_PATH_WCFM/vendor*.js

  # copy assets from WCFM
  cp $WCFM_PATH/dist/assets/index*.css $WE_PATH_WCFM/
  cp $WCFM_PATH/dist/assets/index*.js $WE_PATH_WCFM/
  cp $WCFM_PATH/dist/assets/vendor*.js $WE_PATH_WCFM/


  #CSS_FILE = $(ls /home/rosell/github/webp-express/lib/wcfm | grep 'index.*css' | tr '\n' ' ' | sed 's/\s//')
  CSS_FILE=$(ls $WE_PATH_WCFM | grep 'index.*css' | tr '\n' ' ' | sed 's/\s//')
  JS_FILE=$(ls $WE_PATH_WCFM | grep 'index.*js' | tr '\n' ' ' | sed 's/\s//')


  if [ ! $CSS_FILE ]; then
    echo "No CSS file! - aborting"
    exit
  fi
  if [ ! $JS_FILE ]; then
    echo "No JS file! - aborting"
    exit
  fi

  echo "CSS file: $CSS_FILE"
  echo "JS file: $JS_FILE"

  # Update WCFMPage.PHP references
  sed -i "s/index\..*\.css/$CSS_FILE/g" $WCFMPage_PATH
  sed -i "s/index\..*\.js/$JS_FILE/g" $WCFMPage_PATH
}

if [ ! $1 ]; then
  echo "Missing argument. Must be buildfm, copyfm, build-copyfm or rsync-wc"
  exit
fi

buildwcfm() {
  npm run build --prefix $WCFM_PATH
}

if [ $1 = "copyfm" ]; then
  echo "copyfm"
  copyassets
fi

if [ $1 = "buildfm" ]; then
  echo "buildfm"
  buildwcfm
fi

if [ $1 = "build-copyfm" ]; then
  echo "build-copyfm"
  buildwcfm
  copyassets
fi

rsyncwc() {
  rsync -avh --size-only --exclude '.git' --exclude '.github' --exclude='composer.lock' --exclude='scripts' --exclude='vendor/rosell-dk/webp-convert/.git' --exclude='vendor/rosell-dk/webp-convert/.git' --exclude='.gitignore' "$WC_PATH/src/" "$WE_PATH/vendor/rosell-dk/webp-convert/src"  --delete
}

if [ $1 = "rsync-wc" ]; then
  echo "rsync-wc"
  rsyncwc
fi
```

# Instruction for installing development version, for non-developers :)

To install the development version:
1) Go to https://wordpress.org/plugins/webp-express/advanced/
2) Find the place where it says “Please select a specific version to download”
3) Click “Download”
4) Browse to /wp-admin/plugin-install.php (ie by going to the the Plugins page and clicking “Add new” button in the top)
5) Click “Upload plugin” (button found in the top)
6) The rest is easy
