<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;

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
            $ctx->addMessage(
                'info',
                'WebP Express 0.10 introduces <i>operation modes</i>. Your configuration <i>almost</i> fits the mode called ' .
                    '<i>Standard</i>, however as you have set the <i>Response on failure</i> option to something other than ' .
                    '<i>Original</i>, your setup has been put into <i>Tweaked</i> mode. ' .
                    '<a href="' . Paths::getSettingsUrl() . '">You might want to go and change that</a>.'
            );
        }

        if (isset($config['redirect-to-existing-in-htaccess']) && ($config['redirect-to-existing-in-htaccess'])) {
            $ctx->addMessage(
                'info',
                'In WebP Express 0.10, the <i>.htaccess</i> rules has been altered a bit: The Cache-Control header is now set when ' .
                    'redirecting directly to an existing webp image.<br>' .
                    'You might want to <a href="' . Paths::getSettingsUrl() . '">go to the options page</a> and re-save settings in order to regenerate the <i>.htaccess</i> rules.'
            );
            $ctx->requestHtaccessRegeneration();
        }

        if (!isset($config['redirect-to-existing-in-htaccess'])) {
            $ctx->addMessage(
                'info',
                'In WebP Express 0.10, the "Redirect directly to converted image when available" option is no longer in beta. ' .
                    'You might want to <a href="' . Paths::getSettingsUrl() . '">go and activate it</a>.'
            );
        }
    }
}
