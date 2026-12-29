<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\ConfigToDatabaseMigrator;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\PlatformInfo;

require_once __DIR__ . '/../ConfigToDatabaseMigrator.php';

/**
 * 0.25.12: on Nginx, tell the user the server rewrites may need
 * the config hash. Read-only on the config.
 */
class Migrate17 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (PlatformInfo::isNginx()) {
            $configMigrateSuccess = ConfigToDatabaseMigrator::migrateWodOptionsFileIfNeeded();
            if ($configMigrateSuccess
                && is_array($ctx->config)
                && (!empty($ctx->config['enable-redirection-to-webp-realizer']) || !empty($ctx->config['enable-redirection-to-converter']))) {
                $ctx->addGlobalDismissableMessage('0.25.12/nginx-rewrites-needs-updating');
            }
        }
    }
}
