<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\ConfigToDatabaseMigrator;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

require_once __DIR__ . '/../ConfigToDatabaseMigrator.php';

/**
 * 0.25.11: the wod-options rename must be reflected in the
 * .htaccess rules (new hash). Skips step 17: &hash is no longer
 * required.
 */
class Migrate16 implements MigrationStep
{
    public $skipTo = 17;

    public function up(MigrationContext $ctx)
    {
        $configMigrateSuccess = ConfigToDatabaseMigrator::migrateWodOptionsFileIfNeeded();
        if ($configMigrateSuccess
            && is_array($ctx->config)
            && (!empty($ctx->config['enable-redirection-to-webp-realizer']) || !empty($ctx->config['enable-redirection-to-converter']))) {
            $ctx->requestHtaccessRegeneration();
            $ctx->addGlobalDismissableMessage('0.25.11/updated-htaccess');
        }
    }
}
