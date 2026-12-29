<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\HTAccess;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;

/**
 * 0.26.0: the image-roots .htaccess rules changed shape (#663),
 * and on multisite the uploads image root is now always the main
 * site's uploads dir (#612). Per-site rules in
 * uploads/sites/<id>/.htaccess are deactivated here (they would
 * shadow the main uploads rules); the regenerated rules and
 * wod-options defs land afterwards via the pending regeneration,
 * main-rooted in any blog context.
 */
class Migrate19 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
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

        $ctx->requestHtaccessRegeneration();
        $ctx->requestWodOptionsRegeneration();
    }
}
