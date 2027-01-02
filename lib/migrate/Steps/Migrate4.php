<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * 0.10: cache-control values become (mode, max-age, public), and a
 * non-"original" failure response puts the config into the new
 * "tweaked" operation mode.
 */
class Migrate4 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!is_array($ctx->config)) {
            return;
        }
        $config = &$ctx->config;

        if (isset($config['cache-control'])) {
            switch ($config['cache-control']) {
                case 'no-header':
                    break;
                case 'custom':
                    break;
                default:
                    $config['cache-control-max-age'] = $config['cache-control'];
                    $config['cache-control'] = 'set';
                    $config['cache-control-public'] = true;
            }
        }

        if (isset($config['fail']) && ($config['fail'] != 'original')) {
            $config['operation-mode'] = 'tweaked';
        }

        if (isset($config['redirect-to-existing-in-htaccess']) && ($config['redirect-to-existing-in-htaccess'])) {
            $ctx->requestHtaccessRegeneration();
        }
    }
}
