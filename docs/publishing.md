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
  1. `composer install --no-dev --optimize-autoloader` in order to NOT have dev packages
  2. `composer update`
  3. `composer dump-autoload -o`
  4. Clean away some stuff
    rm -r vendor/rosell-dk/webp-convert/docs
    rm -r vendor/rosell-dk/webp-convert/src/Helpers/*.txt
    rm vendor/rosell-dk/dom-util-for-webp/phpstan.neon
    rm composer.lock
    rmdir vendor/bin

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

And then:

```
cd /var/www/we/svn
svn up
```
PS: On a new computer? - checkout first: `svn co https://plugins.svn.wordpress.org/webp-express/`


If you have deleted folders (check with rsync --dry-run), then do this:
```
cd trunk
svn delete [folder]             (ie: svn delete lib/options/js/0.14.5). It is ok that the folder contains files
svn ci -m 'deleted folder'
```
(workflow cycle: http://svnbook.red-bean.com/en/1.7/svn.tour.cycle.html)

Then time to rsync/robocopy into trunk:
dry-run first:
```sh
cd /var/www/we/svn
rsync -avh --dry-run --exclude '.git' --exclude '.github' --exclude='composer.lock' --exclude='scripts' --exclude='vendor/rosell-dk/webp-convert/.git' --exclude='vendor/rosell-dk/webp-convert/.git' --exclude='.gitignore' ~/github/webp-express/ /var/www/we/svn/trunk/  --delete
```
- and then WITHOUT "--dry-run" (remove "--dry-run" from above, and run)

On Windows with robocopy, we need to convert line endings from CRLF to LF before robocopying:

```powershell
cd C:\code\webp-express
mkdir C:\tmp\webp-express-export
git -c core.autocrlf=false archive -o C:\tmp\webp-express.tar HEAD
tar -xf C:\tmp\webp-express.tar -C C:\tmp\webp-express-export
robocopy C:\tmp\webp-express-export C:\code\webp-express-svn-repo\webp-express\trunk /MIR /XD .svn .github /XF composer.lock .gitignore wrangler.jsonc
```
PS: add "\L" to the robocopy command for dry-run


/MIR mirrors the folder, including deletions (like --delete).
/XD .svn matters: it stops robocopy from purging SVN's metadata folder in the destination.
Names in /XD and /XF match at any depth, like rsync excludes, so .git also covers vendor/rosell-dk/webp-convert/.git. 
The same goes for scripts, which would also exclude a scripts folder inside vendor.
Robocopy exit codes 0 to 7 mean success, so don't be alarmed by a nonzero code.


**It should NOT contain a long list of files! (unless you have run phpreplace)**



## TESTING locally


## TESTING zip

1. Create a zip
   - Rename the "trunk" folder temporarily to "webp-express" and zip it
   - Rename back to "trunk"
   - Move the zip to:
     Linux: /var/www/we/pre-releases/version-number/webp-express.zip
     Windows: C:\code\webp-express-svn-repo\pre-releases\webp-express[version-number].zip
2. Check the zip on local WebP Express docker projects
   - Go to Plugins | Add new and click the "Upload Plugin button"
3. Upload the zip to other sites and test
   - https://lutzenmanagement.dk/wp-admin/plugin-install.php
   - fabeldyr.dk
   ... etc


### Committing
Add new and remove deleted (no need to do anything with the modified):
```
cd svn
svn stat                      (to see what has changed)
svn add --force .             (this will add all new files - https://stackoverflow.com/questions/2120844/how-do-i-add-all-new-files-to-svn)
svn status | grep '^!'        (to see if any files have been deleted)
svn status | grep '^!' | awk '{print $2}' | xargs svn delete --force          (this will delete locally deleted files in the repository as well - see https://stackoverflow.com/questions/4608798/how-to-remove-all-deleted-files-from-repository/33139931)
```

delete like this:
svn delete trunk\vendor\rosell-dk\htaccess-capability-tester\.github

Windows oneline for telling svn to commit the deletions
```powershell
svn status | Where-Object { $_ -match '^!' } | ForEach-Object { svn delete ($_ -replace '^!\s+','') }
```

svn stat should show "D" rather than "!" next to deleted folders and files

Then add a new tag
```
cd svn-repo (/webp-express)
svn cp trunk tags/0.25.17       (this will copy trunk into a new tag)
```

And commit!
```
svn ci -m '0.25.17'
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
