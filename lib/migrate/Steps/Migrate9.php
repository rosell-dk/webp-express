<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\ConvertersHelper;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;

/**
 * 0.14: converter ids/options renamed (gmagickbinary, imagickbinary,
 * gd skip-pngs, wpc url, ewww key), vips moved to the top unless
 * cwebp is first, cache-control-custom and fail values normalized.
 */
class Migrate9 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!is_array($ctx->config)) {
            return;
        }
        $config = &$ctx->config;
        $converters = &$config['converters'];
        if (is_array($converters)) {

            foreach ($converters as $i => $converter) {
                if (!isset($converter['converter'])) {
                    continue;
                }
                if ($converter['converter'] == 'gmagickbinary') {
                    $converters[$i]['converter'] = 'graphicsmagick';
                }
                if ($converter['converter'] == 'imagickbinary') {
                    $converters[$i]['converter'] = 'imagemagick';
                }
            }

            // Change specific converter options
            foreach ($converters as &$converter) {
                if (!isset($converter['converter'])) {
                    continue;
                }
                if (!isset($converter['options'])) {
                    // #273
                    $converter['options'] = [];
                    continue;
                }
                $options = &$converter['options'];

                switch ($converter['converter']) {
                    case 'gd':
                        if (isset($options['skip-pngs'])) {
                            $options['png'] = [
                                'skip' => $options['skip-pngs']
                            ];
                            unset($options['skip-pngs']);
                        }
                        break;
                    case 'wpc':
                        if (isset($options['url'])) {
                            $options['api-url'] = $options['url'];
                            unset($options['url']);
                        }
                        break;
                    case 'ewww':
                        if (isset($options['key'])) {
                            $options['api-key'] = $options['key'];
                            unset($options['key']);
                        }
                        if (isset($options['key-2'])) {
                            unset($options['key-2']);
                        }
                        break;
                }
            }

            $firstActiveAndWorkingConverterId = ConvertersHelper::getFirstWorkingAndActiveConverterId($config);

            // If it aint cwebp, move vips to the top!
            if ($firstActiveAndWorkingConverterId != 'cwebp') {
                $this->moveConverterToTop($config, 'vips');
            }

            if ($config['image-types'] == 1) {
                $ctx->addDismissableMessage('0.14.0/suggest-enable-pngs');
            }
            $ctx->addDismissableMessage('0.14.0/suggest-wipe-because-lossless');
            $ctx->addDismissableMessage('0.14.0/say-hello-to-vips');
        }

        // #235
        $config['cache-control-custom'] = preg_replace('#max-age:#', 'max-age=', $config['cache-control-custom']);

        // #272
        if ($config['fail'] == 'report-as-image') {
            $config['fail'] = 'report';
        }

        $ctx->requestWodOptionsRegeneration();
        if (!empty($config['redirect-to-existing-in-htaccess'])) {
            $ctx->requestHtaccessRegeneration();
        }

        $ctx->addMessage(
            'info',
            'Successfully migrated <i>WebP Express</i> options for 0.14. '
        );
    }

    private function moveConverterToTop(&$config, $converterId)
    {
        if (!isset($config['converters']) || !is_array($config['converters'])) {
            return false;
        }

        $indexOfConverter = -1;
        $converterEntry = null;
        foreach ($config['converters'] as $i => $c) {
            if (isset($c['converter']) && $c['converter'] == $converterId) {
                $indexOfConverter = $i;
                $converterEntry = $c;
                break;
            }
        }
        if ($indexOfConverter > 0) {
            array_splice($config['converters'], $indexOfConverter, 1);
            array_unshift($config['converters'], $converterEntry);
        }
        return false;
    }
}
