<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * The .htaccess rules must be regenerated when redirection to webp
 * is enabled: WebP On Demand rules needed fixing (#520) and the
 * new escape hatch is needed for the File Manager (#521, #522).
 * Also schedules the bulk dummy-files update (kept on cron - it
 * is not correctness-critical).
 */
class Migrate14 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (is_array($ctx->config)
            && (!empty($ctx->config['enable-redirection-to-converter']) || !empty($ctx->config['redirect-to-existing-in-htaccess']))) {
            $ctx->requestHtaccessRegeneration();
        }

        wp_schedule_single_event(time() + 30, 'webp_express_task_bulk_update_dummy_files');
    }
}
