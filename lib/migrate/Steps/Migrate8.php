<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * Historically queued a Gd transparency service notice and the
 * "New in 0.13.0" announcement. Those release-specific notices are
 * no longer relevant (#683), so this step is now a no-op and exists
 * only to keep the version sequence intact.
 */
class Migrate8 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
    }
}
