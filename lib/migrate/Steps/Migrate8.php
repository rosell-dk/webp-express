<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * 0.13: service notice for Gd users about the transparency bug fix.
 * Read-only on the config.
 */
class Migrate8 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!is_array($ctx->config)) {
            return;
        }
        $config = $ctx->config;
        $converters = isset($config['converters']) && is_array($config['converters']) ? $config['converters'] : [];
        if (is_array($converters)) {

            $firstActiveAndWorking;
            foreach ($converters as $converter) {
                if (is_string($converter)) {
                    continue;
                }
                if (!isset($converter['converter'])) {
                    continue;
                }
                if (isset($converter['deactivated']) && $converter['deactivated']) {
                    continue;
                }
                if (isset($converter['working']) && !$converter['working']) {
                    continue;
                }
                $firstActiveAndWorking = $converter;
                break;
            }
            if (isset($firstActiveAndWorking)) {
                if (isset($firstActiveAndWorking['converter']) && $firstActiveAndWorking['converter'] == 'gd') {

                    // First working converter is Gd.
                    if (isset($firstActiveAndWorking['options']['skip-pngs']) && $firstActiveAndWorking['options']['skip-pngs'] === false) {
                        $ctx->addMessage(
                        'info',
                        'Service notice from WebP Express:<br>' .
                            'You have been using <i>Gd</i> to convert PNGs. ' .
                            'However, due to a bug, in some cases transparency was lost in the webp. ' .
                            'It is recommended that you delete and reconvert all PNGs. ' .
                            'There are new buttons for doing just that on the ' .
                            '<a href="' . \WebPExpress\Paths::getSettingsUrl() . '">settings screen</a> (look below the conversion methods).'
                    );

                    } else {

                        $ctx->addMessage(
                        'info',
                        'Service notice from WebP Express:<br>' .
                            'You have configured <i>Gd</i> to skip converting PNGs. ' .
                            'However, the <i>Gd</i> conversion method has been fixed and is doing ok now!'
                    );
                    }
                }
            }
        }

            $ctx->addMessage(
            'info',
            'New in WebP Express 0.13.0:' .
                '<ul style="list-style-type:disc; list-style-position: inside">' .
                '<li>Bulk Conversion</li>' .
                '<li>New option to automatically convert images upon upload</li>' .
                '<li>Better support for Windows servers</li>' .
                '<li>- <a href="https://github.com/rosell-dk/webp-express/milestone/16?closed=1" target="_blank">and more</a></li>' .
                '</ul>'
        );
    }
}
