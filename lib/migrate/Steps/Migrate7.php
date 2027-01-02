<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * 0.12: operation-mode values renamed, obsolete key removed, and
 * configurations matching the new "No conversion" mode moved to it.
 */
class Migrate7 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!is_array($ctx->config)) {
            return;
        }
        $config = &$ctx->config;

        if ($config['operation-mode'] == 'just-redirect') {
            $config['operation-mode'] = 'no-conversion';
        }
        if ($config['operation-mode'] == 'no-varied-responses') {
            $config['operation-mode'] = 'cdn-friendly';
        }
        if ($config['operation-mode'] == 'varied-responses') {
            $config['operation-mode'] = 'varied-image-responses';
        }
        if (isset($config['do-not-pass-source-in-query-string'])) {
            unset($config['do-not-pass-source-in-query-string']);
        }

        // Migrate some configurations to the new "No conversion" mode
        if ((!$config['enable-redirection-to-webp-realizer']) && (!$config['enable-redirection-to-converter']) && ($config['destination-folder'] == 'mingled') && ($config['operation-mode'] == 'cdn-friendly') && (!($config['web-service']['enabled']))) {
            $config['operation-mode'] = 'no-conversion';
        }

        $ctx->requestWodOptionsRegeneration();

        // The webp realizer rules were erroneous, so recreate rules if necessary (see issue #195)
        if (($config['enable-redirection-to-webp-realizer']) && ($config['destination-folder'] != 'mingled')) {
            $ctx->requestHtaccessRegeneration();
        }
    }
}
