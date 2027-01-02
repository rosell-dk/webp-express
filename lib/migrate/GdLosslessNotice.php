<?php

namespace WebPExpress\Migrations;

use \WebPExpress\ConvertersHelper;

/**
 * Decides whether - and which - notice to show about Gd now being able
 * to encode lossless WebP (webp-convert 2.10.0+).
 *
 * The logic is kept here (and out of the message template) so it can be
 * unit tested with fabricated configurations.
 */
class GdLosslessNotice
{
    const MESSAGE_ID = '0.26.0/gd-lossless';

    /**
     * Converters that can produce lossless WebP.
     *
     * Gd is added conditionally, as it depends on the runtime.
     * Ewww is included because its service automatically chooses lossless
     * encoding for PNGs, even though it does not expose an encoding option.
     */
    private static $losslessCapableConverterIds = [
        'cwebp',
        'vips',
        'ffmpeg',
        'imagick',
        'gmagick',
        'imagemagick',
        'graphicsmagick',
        'wpc',
        'ewww'
    ];

    /**
     * Whether Gd can encode lossless WebP on this system.
     *
     * @return boolean
     */
    public static function gdSupportsLossless()
    {
        return ConvertersHelper::gdSupportsLossless();
    }

    /**
     * Get ids of working and active converters that can encode lossless WebP.
     *
     * @param  array    $config
     * @param  boolean  $gdSupportsLossless   (optional) Defaults to the runtime check
     *
     * @return array
     */
    public static function getLosslessCapableConverterIds($config, $gdSupportsLossless = null)
    {
        if (is_null($gdSupportsLossless)) {
            $gdSupportsLossless = self::gdSupportsLossless();
        }
        $capable = self::$losslessCapableConverterIds;
        if ($gdSupportsLossless) {
            $capable[] = 'gd';
        }
        return array_values(array_intersect(
            ConvertersHelper::getWorkingAndActiveConverterIds($config),
            $capable
        ));
    }

    /**
     * Get ids of lossless capable converters, except Gd.
     *
     * @param  array    $config
     * @param  boolean  $gdSupportsLossless   (optional) Defaults to the runtime check
     *
     * @return array
     */
    public static function getOtherLosslessCapableConverterIds($config, $gdSupportsLossless = null)
    {
        return array_values(array_diff(
            self::getLosslessCapableConverterIds($config, $gdSupportsLossless),
            ['gd']
        ));
    }

    /**
     * Determine which notice variant applies.
     *
     * @param  array    $config
     * @param  boolean  $gdSupportsLossless   (optional) Defaults to the runtime check
     *
     * @return string|null   One of:
     *                       "pngs-disabled-gd-only", "pngs-disabled-others",
     *                       "gd-first"
     *                       - or null when no notice applies.
     */
    public static function getNoticeVariant($config, $gdSupportsLossless = null)
    {
        if (is_null($gdSupportsLossless)) {
            $gdSupportsLossless = self::gdSupportsLossless();
        }
        if (!$gdSupportsLossless) {
            return null;
        }
        if (!in_array('gd', ConvertersHelper::getActiveConverterIds($config))) {
            return null;
        }

        $imageTypes = (isset($config['image-types']) ? intval($config['image-types']) : 0);

        // PNG conversion is disabled (only JPEGs)
        if ($imageTypes == 1) {
            $otherLosslessIds = self::getOtherLosslessCapableConverterIds($config, true);
            return ((count($otherLosslessIds) == 0) ? 'pngs-disabled-gd-only' : 'pngs-disabled-others');
        }

        // Gd is first in the stack
        if (($imageTypes & 2) && (ConvertersHelper::getFirstWorkingAndActiveConverterId($config) == 'gd')) {
            return 'gd-first';
        }

        return null;
    }
}
