<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * Historically told Nginx users their hand-written rewrite rules
 * may need updating for the config hash. The hash is no longer
 * required, so the notice is obsolete (#683) and this step is now
 * a no-op that keeps the version sequence intact.
 */
class Migrate17 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
    }
}
