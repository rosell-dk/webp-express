<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * 0.15.1: the .htaccess rules must be regenerated in the new
 * shape. No config changes - the step exists to flag the
 * regeneration for the finalizer (#683).
 */
class Migrate12 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        $ctx->requestHtaccessRegeneration();
    }
}
