<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * Historically ran fresh converter tests during migration to
 * recommend the new ffmpeg converter to Gd/EWWW users.
 *
 * Gone (#683, #685): converter tests must not run during a
 * migration, and converter recommendations belong in the settings
 * page notifications, evaluated in the normal request cycle.
 * This step is now a no-op and exists only to keep the version
 * sequence intact.
 */
class Migrate13 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
    }
}
