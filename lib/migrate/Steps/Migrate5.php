<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\CacheMover;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;

/**
 * 0.11+: operation-mode values renamed. Regenerating wod-options
 * here ensures the new "paths" option is present, which "mingled"
 * mode needs to tell uploads images from others.
 */
class Migrate5 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!is_array($ctx->config)) {
            return;
        }

        if ($ctx->config['operation-mode'] == 'just-convert') {
            $ctx->config['operation-mode'] = 'no-varied-responses';
        }
        if ($ctx->config['operation-mode'] == 'standard') {
            $ctx->config['operation-mode'] = 'varied-responses';
        }

        // Moving destination in v0.10 might have created bad permissions - fix them
        CacheMover::chmodFixSubDirs(Paths::getCacheDirAbs(), true);
        CacheMover::chmodFixSubDirs(Paths::getUploadDirAbs(), false);

        $ctx->requestWodOptionsRegeneration();

        $ctx->addMessage(
            'info',
            'Successfully migrated <i>WebP Express</i> options for 0.11+'
        );
    }
}
