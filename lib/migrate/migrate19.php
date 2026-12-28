<?php

namespace WebPExpress;

use \WebPExpress\HTAccess;
use \WebPExpress\Option;
use \WebPExpress\Paths;

function webpexpress_migrate19() {

    // Update migrate version right away to minimize risk of running the update twice in a multithreaded environment
    Option::updateOption('webp-express-migration-version', '19');

    if (!is_multisite()) {
        return;
    }

    // The multisite destination convention changed (#612): the uploads image
    // root is now always the MAIN site's uploads dir, so sites/<id> flows
    // through the relative path. Two kinds of legacy artifacts from
    // per-site-activated installs have to go:
    //
    // 1. The WebP Express rules in uploads/sites/<id>/.htaccess. They were
    //    written anchored on that sub-site uploads dir, and Apache serves
    //    sub-site requests with the deeper .htaccess's rules - shadowing the
    //    (now correct) rules in the main uploads .htaccess. Deactivate them
    //    where they carry our marker. (Related old report: #478.)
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

    // 2. The stored wod-options defs (rooted at uploads/sites/<id> on
    //    per-site installs) and the .htaccess rules. Regeneration is
    //    deferred to a cron event, like in migrate14-16, because it runs
    //    the capability self-tests (HTTP loopback) which do not belong in
    //    the admin_init request that runs this migration. Post-fix, the
    //    regenerated defs and rules are main-rooted in any blog context.
    wp_schedule_single_event(time() + 1, 'webp_express_task_regenerate_config_and_htaccess');
}

webpexpress_migrate19();
