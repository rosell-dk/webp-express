<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;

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

        $msg = 'Successfully migrated <i>WebP Express</i> options for 0.12. ';
        // The webp realizer rules were erroneous, so recreate rules if necessary (see issue #195)
        if (($config['enable-redirection-to-webp-realizer']) && ($config['destination-folder'] != 'mingled')) {
            $msg .= 'Also fixed <a target="_blank" href="https://github.com/rosell-dk/webp-express/issues/195">buggy</a> <i>.htaccess</i> rules. ';
            $ctx->requestHtaccessRegeneration();
        }

        if (!$config['alter-html']['enabled']) {
            if ($config['operation-mode'] == 'varied-responses') {
                $msg .= '<br>In WebP Express 0.12, the <i>Alter HTML</i> option is no longer in beta. ' .
                    '<i>You should consider to go and <a href="' . Paths::getSettingsUrl() . '">activate it</a></i> - ' .
                    'It works great in <i>Varied Image Responses</i> mode too. ';
            } else {
                $msg .= '<br>In WebP Express 0.12, Alter HTML is no longer in beta. ' .
                    '<i>Now would be a good time to <a href="' . Paths::getSettingsUrl() . '">go and activate it!</a></i>. ';
            }
        }

        // Fresh-news announcement: the runner drops info messages of
        // intermediate steps, so this only surfaces on a direct upgrade
        $msg .= '<br><br>Btw: From this release and onward, WebP Express is <i>multisite compliant</i>.';

        $ctx->addMessage('info', $msg);

        if ($config['operation-mode'] == 'no-conversion') {
            $ctx->addMessage(
                'info',
                'WebP Express introduces a new operation mode: "No conversion". ' .
                    'Your configuration has been migrated to this mode, because your previous settings matched that mode (nothing where set up to trigger a conversion).'
            );
        }
    }
}
