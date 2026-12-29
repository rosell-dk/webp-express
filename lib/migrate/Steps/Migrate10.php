<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * 0.14.9: wpc api-version and cwebp method/size options become
 * integers. The wod-options regeneration flags the newly available
 * redirection options for the scripts.
 */
class Migrate10 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!is_array($ctx->config)) {
            return;
        }

        $converters = &$ctx->config['converters'];
        if (is_array($converters)) {
            foreach ($converters as &$converter) {
                if (!isset($converter['converter'])) {
                    continue;
                }
                $options = &$converter['options'];

                switch ($converter['converter']) {
                    case 'wpc':
                        if (isset($options['api-version'])) {
                            $options['api-version'] = intval($options['api-version']);
                        } else {
                            $options['api-version'] = 1;
                        }
                        break;
                    case 'cwebp':
                        if (isset($options['method'])) {
                            $options['method'] = intval($options['method']);
                        } else {
                            $options['method'] = 6;
                        }
                        if (isset($options['size-in-percentage'])) {
                            $options['size-in-percentage'] = intval($options['size-in-percentage']);
                        }
                        break;
                }
            }
        }

        $ctx->requestWodOptionsRegeneration();

        $ctx->addMessage(
            'info',
            'Successfully migrated <i>WebP Express</i> options for 0.14.9.'
        );
    }
}
