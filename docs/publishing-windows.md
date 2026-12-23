*These instructions are actually just notes for myself*. Some commands work only in my environment.

If it is only the README.txt that has been changed:

1. Validate the readme: https://wordpress.org/plugins/developers/readme-validator/
2. Update the tag below to current
3. Update the commit message below
4. Run the below
```
cd /var/www/we/svn/
cp ~/github/webp-express/README.txt trunk
cp ~/github/webp-express/README.txt tags/0.20.1
svn status
svn ci -m 'minor change in README (now tested with Wordpress 5.8 RC2)'
```

After that, check out if it is applied, on http://plugins.svn.wordpress.org/webp-express/

and here:
https://wordpress.org/plugins/webp-express/

'changelog.txt' changed too?
WELL - DON'T PUBLISH THAT, without publishing a new release. Wordfence will complain!

-------------------


before rsync, do this:
- 
- Update composer if packages have been updated
  (1. `composer install --no-dev --optimize-autoloader` in order to NOT have dev packages)
  2. `composer update --no-dev`
  3. `composer dump-autoload -o --no-dev`
  4. Clean away some stuff
  ```powershell
    rm -r vendor/rosell-dk/webp-convert/docs
    rm -r vendor/rosell-dk/webp-convert/src/Helpers/*.txt
    rm vendor/rosell-dk/dom-util-for-webp/phpstan.neon
    rm composer.lock
    rmdir -r vendor/bin
  ```

- Make sure you remembered to update version in:
  1. the *webp-express.php* file
  2. in `lib/options/enqueue_scripts.php`
  3. in `lib/classes/ConvertHelperIndependent.php`
  4. in `README.txt` (Stable tag) - UNLESS IT IS A PRE-RELEASE :)
- Perhaps make some final improvements of the readme.
    Inspiration: https://www.smashingmagazine.com/2011/11/improve-wordpress-plugins-readme-txt/
https://pippinsplugins.com/how-to-properly-format-and-enhance-your-plugins-readme-txt-file-for-the-wordpress-org-repository/
- Make sure you upgraded the *Upgrade Notice* section.
- Skim: https://codex.wordpress.org/Writing_a_Plugin
- https://developer.wordpress.org/plugins/wordpress-org/
- Validate the readme: https://wordpress.org/plugins/developers/readme-validator/
- Update contributions sections in `README.txt` as well as `README.md`
- Make sure you have pushed the latest commits to github
- Make sure you have released the new version on github
  (GitHub release zips are generated from git and honor file modes - the
  bundled cwebp binaries must be 100755 in git, or they arrive non-executable
  on Linux/macOS; `composer test` guards this, see issue #641)

## Syncing to SVN (automated)

The copy steps are automated by `scripts/sync-to-svn.ps1` (issue #640). It does:

1. `svn up`
2. robocopy /MIR source → `trunk/`, with one explicit exclude list
   (`.svn`, `.git`, `.github`, `.vscode`, `.phpunit.cache`, `vendor-dev`, `drafts`,
   `docs`, `tests`, `scripts`, `assets`, plus dev config files). Names match at
   any depth, so vendor dev leftovers (`docs/`, `tests/`, `.github/` inside
   vendor packages) are excluded too. `test/` (runtime fixtures) is NOT excluded.
3. robocopy /MIR `assets/` → the SVN **root** `assets/` (artwork belongs next to
   `trunk/` and `tags/`, not inside trunk)
4. Removes excluded dirs that robocopy leaves behind in trunk (trunk/docs,
   trunk/assets, vendor leftovers)
5. `svn add --force` for new files, `svn delete` for removed files
6. Maps git file modes (`100755`) to `svn:executable` in trunk. Windows cannot
   carry the exec bit, so without this the bundled cwebp binaries arrive
   non-executable on Linux/macOS (issue #641). Git is the authority: upstream
   webp-convert commits the binaries as 100755.
7. Prints `svn status` for review

It NEVER commits and NEVER tags. Dry-run by default:

```powershell
.\scripts\sync-to-svn.ps1            # dry-run: shows what would happen
.\scripts\sync-to-svn.ps1 -Apply     # do the sync (still no commit)
```

PS: On a new computer? - checkout first: `svn co https://plugins.svn.wordpress.org/webp-express/`
PS: The SVN path defaults to `C:\code\webp-express-svn-repo\webp-express`; override with `-SvnPath`.

After running with `-Apply`, review:

```
svn status
```

**It should NOT contain a long list of files! (unless you have run phpreplace,
or the source is ahead of the last release)**

Manual fallback (the old robocopy flow), if the script is ever unavailable:
```powershell
robocopy C:\code\webp-express C:\code\webp-express-svn-repo\webp-express\trunk /MIR /XD .svn .github .git .vendor-dev docs tests scripts assets /XF composer.lock .gitignore wrangler.jsonc phpunit.xml.dist phpcs.xml.dist AGENTS.md
```
Then delete `trunk\tests`, `trunk\phpunit.xml.dist` etc. manually, and handle
svn add/delete as described in the Committing section below.
/MIR mirrors the folder, including deletions (like --delete).
/XD .svn matters: it stops robocopy from purging SVN's metadata folder in the destination.
Robocopy exit codes 0 to 7 mean success, so don't be alarmed by a nonzero code.
(workflow cycle: http://svnbook.red-bean.com/en/1.7/svn.tour.cycle.html)



## TESTING locally


## TESTING zip

PS: A zip created on Windows cannot carry unix permissions. The bundled cwebp
binaries will be non-executable after installing such a zip on Linux, even
though SVN has `svn:executable` set (issue #641). Either chmod the binaries on
the test site after install, or build the test zip from a Linux SVN checkout
(`svn co` restores the exec bit). The official WordPress.org download zip is
generated server-side from SVN on Linux and honors `svn:executable`.

1. Create a zip
   - Rename the "trunk" folder temporarily to "webp-express" and zip it
   - Rename back to "trunk"
   - Move the zip to:    Windows: C:\code\webp-express-svn-repo\pre-releases\[version-number]\webp-express.zip
2. Check the zip on local WebP Express docker projects
   - Go to Plugins | Add new and click the "Upload Plugin button"
3. Upload the zip to other sites and test
   - https://lutzenmanagement.dk/wp-admin/plugin-install.php
   - fabeldyr.dk
   ... etc


### Committing
`sync-to-svn.ps1 -Apply` already stages adds and deletions, so normally you can
skip straight to tagging. Manual fallback (no need to do anything with the modified):
```
cd svn
svn stat                      (to see what has changed)
svn add --force .             (this will add all new files - https://stackoverflow.com/questions/2120844/how-do-i-add-all-new-files-to-svn)
svn status | grep '^!'        (to see if any files have been deleted)
```

delete like this:
svn delete trunk\vendor\rosell-dk\htaccess-capability-tester\.github

Powershell oneline for telling svn to commit the deletions
```powershell
svn status | Where-Object { $_ -match '^!' } | ForEach-Object { svn delete ($_ -replace '^!\s+','') }
```

svn stat should show "D" rather than "!" next to deleted folders and files



Then add a new tag
```
cd svn-repo (/webp-express)
svn update
svn cp trunk tags/0.25.20       (this will copy trunk into a new tag)
```

And commit!
```
svn ci -m '0.25.20'
```


After that, check out if it is applied, on http://plugins.svn.wordpress.org/webp-express/
And then, of course, test the update
... And THEN. Grab a beer and celebrate!

And lastly, check if there are any new issues on https://coderisk.com


# New:

# svn co https://plugins.svn.wordpress.org/webp-express /var/www/webp-express-tests/svn


BTW: Link til referral (optimole): https://app.impact.com/



# On brand new system:

1. Install svn
`sudo apt-get install subversion`

2. create dir for plugin, and `cd` into it
3. Check out
`svn co https://plugins.svn.wordpress.org/webp-express my-local-dir` (if in dir, replace "my-lockal-dir" with ".")
