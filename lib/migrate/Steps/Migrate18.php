<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\ConvertersHelper;
use \WebPExpress\Migrations\GdLosslessNotice;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

require_once __DIR__ . '/../GdLosslessNotice.php';

/**
 * 0.26.0: queue the Gd lossless notice when Gd is actually in use
 * and can encode lossless. The message itself re-evaluates the
 * more specific conditions when rendered.
 */
class Migrate18 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!GdLosslessNotice::gdSupportsLossless()) {
            return;
        }
        if (!is_array($ctx->config)) {
            return;
        }
        if (!in_array('gd', ConvertersHelper::getActiveConverterIds($ctx->config))) {
            return;
        }

        $ctx->addGlobalDismissableMessage(GdLosslessNotice::MESSAGE_ID);
    }
}
