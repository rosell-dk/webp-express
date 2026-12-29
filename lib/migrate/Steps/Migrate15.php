<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\ConfigToDatabaseMigrator;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;

require_once __DIR__ . '/../ConfigToDatabaseMigrator.php';

/**
 * 0.25.10: the wod-options file gets its randomized name, so the
 * .htaccess rules must be regenerated to carry the new hash.
 * Skips steps 16-17: installs that did not pass through 0.25.10 do
 * not need them.
 */
class Migrate15 implements MigrationStep
{
    public $skipTo = 17;

    public function up(MigrationContext $ctx)
    {
        Paths::createIndexPHPInConfigDirIfMissing();

        // The config file itself is migrated to the database by the
        // runner (see ConfigToDatabaseMigrator); what remains here is
        // the wod-options rename, which keeps its randomized name.
        $configMigrateSuccess = ConfigToDatabaseMigrator::migrateWodOptionsFileIfNeeded();
        if ($configMigrateSuccess) {
            if (is_array($ctx->config)
                && (!empty($ctx->config['enable-redirection-to-webp-realizer']) || !empty($ctx->config['enable-redirection-to-converter']))) {
                $ctx->requestHtaccessRegeneration();
            }
        }
        $ctx->addGlobalDismissableMessage(
            $configMigrateSuccess ? '0.25.10/renamed-config-file' : '0.25.10/failed-renaming-config-file'
        );
    }
}
