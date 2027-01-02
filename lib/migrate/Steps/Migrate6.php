<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\HTAccess;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;

/**
 * Fix the records of which .htaccess files contain our rules
 * (#169), and regenerate the root rules if they are placed there
 * (they would otherwise also apply to wp-admin). The regeneration
 * itself is deferred to the finalizer (#683) - this step is never
 * the final one, the migration target has long moved past it.
 */
class Migrate6 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (HTAccess::isInActiveHTAccessDirsArray('index')) {
            $ctx->requestHtaccessRegeneration();
        }

        $dirsToFix = [
            'index',
            'home',
            'wp-content',
            'plugins',
            'uploads'
        ];
        foreach ($dirsToFix as $dirId) {
            $this->fixHtaccessRecordsForDir($dirId);
        }
    }

    private function fixHtaccessRecordsForDir($dirId)
    {
        $haveRules = HTAccess::haveWeRulesInThisHTAccess(Paths::getAbsDirById($dirId) . '/.htaccess');

        // PS: $haveRules may be null, meaning "maybe"
        if ($haveRules === true) {
            HTAccess::addToActiveHTAccessDirsArray($dirId);
        }
        if ($haveRules === false) {
            HTAccess::removeFromActiveHTAccessDirsArray($dirId);
        }
    }
}
