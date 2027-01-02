<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * 0.26.0: image-root definitions now store abs-path unconditionally and
 * rel-path optionally per root (#696). Readers tolerate the old either/or
 * shape indefinitely; requesting a regeneration writes the new shape into
 * wod-options.json and, once the full regeneration succeeds, stamps a
 * new-format foundation.
 *
 * The stored historical foundation values are NOT rewritten here: until
 * regeneration succeeds they must keep describing what the files on disk
 * were actually built from (drift detection and CacheMover rely on it).
 */
class Migrate20 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        $ctx->requestHtaccessRegeneration();
        $ctx->requestWodOptionsRegeneration();
    }
}
