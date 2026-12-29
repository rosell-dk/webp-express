<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * Historically emptied the image cache when the imagick converter
 * was working (its output was poor quality in that era) and queued
 * "what's new" messages, based on a fresh converter test.
 *
 * Both are gone (#683): converter tests must not run during a
 * migration, the affected installs are over a decade old, and
 * "what's new" notices for skipped releases are exactly the stale
 * messages the pipeline suppresses. This step is now a no-op and
 * exists only to keep the version sequence intact.
 */
class Migrate2 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
    }
}
