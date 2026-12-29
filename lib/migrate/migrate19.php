<?php

namespace WebPExpress;

use \WebPExpress\HTAccess;
use \WebPExpress\Option;
use \WebPExpress\Paths;

function webpexpress_migrate19() {

    // Update migrate version right away to minimize risk of running the update twice in a multithreaded environment
    Option::updateOption('webp-express-migration-version', '19');

    // Multisite (#612): the uploads image root is now always the MAIN
    // site's uploads dir, so sites/<id> flows through the relative path.
    // The WebP Express rules in uploads/sites/<id>/.htaccess were written
    // anchored on that sub-site uploads dir, and Apache serves sub-site
    // requests with the deeper .htaccess's rules - shadowing the (now
    // correct) rules in the main uploads .htaccess. Deactivate them
    // where they carry our marker. (Related old report: #478.)
    // This must happen before the regeneration below, so the regenerated
    // rules land only in the main uploads .htaccess.
    if (is_multisite()) {
        $sitesDir = Paths::getUploadDirAbs() . '/sites';
        if (is_dir($sitesDir)) {
            $siteDirs = glob($sitesDir . '/*', GLOB_ONLYDIR);
            if ($siteDirs !== false) {
                foreach ($siteDirs as $siteDir) {
                    if (!is_numeric(basename($siteDir))) {
                        continue;
                    }
                    $filename = $siteDir . '/.htaccess';
                    if (HTAccess::haveWeRulesInThisHTAccess($filename) === true) {
                        HTAccess::saveHTAccessRulesToFile($filename, '# The rules have left the building', false);
                    }
                }
            }
        }
    }

    // The image-roots .htaccess rules changed shape (#663): the source
    // capture is now anchored on %{REQUEST_URI} with the image root's URL
    // prefix. Existing installs keep working with the old rules, but they
    // would not gain the move resilience until the next save or drift
    // regeneration - so regenerate once. The stored wod-options defs
    // (rooted at uploads/sites/<id> on per-site multisite installs) are
    // regenerated along with the rules; post-fix they are main-rooted in
    // any blog context. Regeneration is deferred to a cron event, like in
    // migrate14-16, because it runs the capability self-tests (HTTP
    // loopback) which do not belong in the admin_init request that runs
    // this migration.
    wp_schedule_single_event(time() + 1, 'webp_express_task_regenerate_config_and_htaccess');
}

webpexpress_migrate19();
