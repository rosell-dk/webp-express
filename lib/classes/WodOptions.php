<?php

namespace WebPExpress;

/**
 * Generation, reading and file management for wod-options.json (#283, #700).
 *
 * The standalone converter scripts (webp-on-demand / webp-realizer) read
 * this generated JSON file through WodConfigLoader; it is written by the
 * admin side and contains converter API keys, so it is only kept when
 * needed (see isNeeded()).
 */
class WodOptions
{
    /**
     * Load the generated wod-options file, falling back to the legacy
     * predictable filename during the pre-migration window (#283/#683).
     *
     * @return array|false
     */
    public static function load()
    {
        $options = FileHelper::loadJSONOptions(Paths::getWodOptionsFileName());
        if ($options === false) {
            // Pre-CVE-2025-11379 window (see Config::loadConfig()): the
            // migration renames this file, but a read before it ran
            // should still find the predictable legacy name.
            $options = FileHelper::loadJSONOptions(Paths::getOldWodOptionsFileName());
        }
        return $options;
    }

    /**
     * Generate the wod-options data structure from a configuration array.
     *
     * @param  array       $config
     * @param  array|null  $capabilityTests  Optional override with the exact
     *                                       capability results being used
     *                                       for this generation (not yet
     *                                       stamped into the foundation)
     *
     * @return array
     */
    public static function generate($config, $capabilityTests = null)
    {
        // WebP convert options
        // --------------------
        $wc = [
            'converters' => []
        ];

        // Add active converters
        foreach ($config['converters'] as $converter) {
            if (isset($converter['deactivated']) && ($converter['deactivated'])) {
                continue;
            }
            $wc['converters'][] = $converter;
        }

        // Clean the converter options from junk
        foreach ($wc['converters'] as &$c) {

            // In cwebp converter options (here in webp express), we have a checkbox "set size"
            // - there is no such option in webp-convert - so remove.
            if ($c['converter'] == 'cwebp') {
                if (isset($c['options']['set-size']) && $c['options']['set-size']) {
                    unset($c['options']['set-size']);
                } else {
                    unset($c['options']['set-size']);
                    unset($c['options']['size-in-percentage']);
                }
            }

            if ($c['converter'] == 'ewww') {
                $c['options']['check-key-status-before-converting'] = false;
            }

            // 'id', 'working' and 'error' attributes are used internally in webp-express,
            // no need to have it in the wod configuration file.
            unset($c['id']);
            unset($c['working']);
            unset($c['error']);
            // Temporary pauses are signalled to the standalone scripts via
            // the flags folder, not via wod-options (#687).
            unset($c['paused-until']);

            if (isset($c['options']['quality']) && ($c['options']['quality'] == 'inherit')) {
                unset($c['options']['quality']);
            }
            /*
            if (!isset($c['options'])) {
                $c = $c['converter'];
            }*/
        }

        // Create jpeg options
        // https://github.com/rosell-dk/webp-convert/blob/master/docs/v2.0/converting/introduction-for-converting.md#png-og-jpeg-specific-options

        $auto = (isset($config['quality-auto']) && $config['quality-auto']);
        $wc['jpeg'] = [
            'encoding' => $config['jpeg-encoding'],
            'quality' => ($auto ? 'auto' : $config['quality-specific']),
        ];
        if ($auto) {
            $wc['jpeg']['default-quality'] = $config['quality-specific'];
            $wc['jpeg']['max-quality'] = $config['max-quality'];
            $wc['jpeg']['auto-limit-headroom'] = $config['jpeg-auto-limit-headroom'];
        }
        if ($config['jpeg-encoding'] != 'lossy') {
            if ($config['jpeg-enable-near-lossless']) {
                $wc['jpeg']['near-lossless'] = $config['jpeg-near-lossless'];
            } else {
                $wc['jpeg']['near-lossless'] = 100;
            }
        }

        // Create png options
        // ---
        $wc['png'] = [
            'encoding' => $config['png-encoding'],
            'quality' => $config['png-quality'],
        ];
        if ($config['png-encoding'] != 'lossy') {
            if ($config['png-enable-near-lossless']) {
                $wc['png']['near-lossless'] = $config['png-near-lossless'];
            } else {
                $wc['png']['near-lossless'] = 100;
            }
        }
        if ($config['png-encoding'] != 'lossless') {
            // Only relevant for pngs, and only for "lossy" (and thus also "auto")
            $wc['png']['alpha-quality'] = $config['alpha-quality'];
        }

        // Other convert options
        $wc['metadata'] = $config['metadata'];
        $wc['log-call-arguments'] = true; // $config['log-call-arguments'];

        // WebP Express does not expose the "allow-lossy-fallback" option.
        // Keep the fallback enabled: when a converter cannot encode losslessly,
        // there may be no other converter to pick up the conversion.
        $wc['allow-lossy-fallback'] = true;

        // Serve options
        // -------------
        $serve = [
            'serve-image' => [
                'headers' => [
                    'cache-control' => false,
                    'content-length' => true,
                    'content-type' => true,
                    'expires' => false,
                    'last-modified' => true,
                    //'vary-accept' => false        // This must be different for webp-on-demand and webp-realizer
                ]
            ]
        ];
        if ($config['cache-control'] != 'no-header') {
            $serve['serve-image']['cache-control-header'] = Config::getCacheControlHeader($config);
            $serve['serve-image']['headers']['cache-control'] = true;
            $serve['serve-image']['headers']['expires'] = true;
        }
        $serve['fail'] = $config['fail'];


        // WOD options
        // -------------
        $capTests = is_array($capabilityTests)
            ? $capabilityTests
            : RuntimeConfigFoundation::getCapabilityTests($config);
        $wod = [
            'enable-logging' => $config['enable-logging'],
            'enable-redirection-to-converter' => $config['enable-redirection-to-converter'],
            'enable-redirection-to-webp-realizer' => $config['enable-redirection-to-webp-realizer'],
            'destination-extension' => $config['destination-extension'],
            'destination-folder' => $config['destination-folder'],
            'forward-query-string' => $config['forward-query-string'],
            //'method-for-passing-source' => $config['method-for-passing-source'],
            'image-roots' => Paths::getImageRootsDef(),
            'success-response' => $config['success-response'],
        ];
        if ($capTests !== false) {
            // The standalone scripts read the results under this historical
            // key from the generated wod-options file.
            $wod['base-htaccess-on-these-capability-tests'] = $capTests;
        }


        // Put it all together
        // -------------

        //$options = array_merge($wc, $serve, $wod);

        // I'd like to put the webp-convert options in its own key,
        // but it requires some work. Postponing it to another day that I can uncomment the two next lines (and remove the one above)
        //$wc = array_merge($wc, $serve);
        //$options = array_merge($wod, ['webp-convert' => $wc]);

        //$options = array_merge($wod, array_merge($serve, ['conversion' => $wc]));

        $options = [
            'wod' => $wod,
            'webp-convert' => array_merge($serve, ['convert' => $wc])
        ];


        return $options;
    }

    /**
     * Save the wod-options data structure to the generated file.
     *
     * @param  array  $options
     *
     * @return boolean
     */
    public static function save($options)
    {
        if (Paths::createConfigDirIfMissing()) {
            return FileHelper::saveJSONOptions(Paths::getWodOptionsFileName(), $options);
        }
        return false;
    }

    /**
     * Is the generated wod-options file needed at all (#283)?
     *
     * Only the standalone scripts read it - webp-on-demand.php
     * ("redirection to converter") and webp-realizer.php ("create webp
     * upon request") - and it contains converter API keys, so when
     * neither redirection is enabled we only keep it when we cannot
     * positively prove that our .htaccess rules are what serves image
     * requests:
     *
     * - either redirection option enabled -> needed, always.
     * - server software not positively Apache/LiteSpeed -> needed.
     *   Nginx installs use hand-written rules pointing at the wod
     *   scripts that the plugin cannot see (the scripts even waive
     *   their option check there), and in dual setups (Apache/PHP
     *   handling requests, nginx serving images) the save request
     *   cannot identify the image server.
     * - capability probes not both positively true -> needed
     *   (fail-safe). modRewriteWorking and passThroughEnvWorking are
     *   HTTP loopback probes that can only pass when the serving stack
     *   actually processes our .htaccess rewrite rules.
     *
     * @param  array       $config
     * @param  string|null $serverSoftware   Injectable for tests; null
     *                                       reads $_SERVER['SERVER_SOFTWARE']
     * @param  array|null  $capabilityTests  Optional override with the exact
     *                                       capability results being used
     *
     * @return boolean
     */
    public static function isNeeded($config, $serverSoftware = null, $capabilityTests = null)
    {
        if (!empty($config['enable-redirection-to-converter']) || !empty($config['enable-redirection-to-webp-realizer'])) {
            return true;
        }
        if (is_null($serverSoftware)) {
            $serverSoftware = isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '';
        }
        $serverSoftware = strtolower((string) $serverSoftware);
        $isHtaccessServer = ((strpos($serverSoftware, 'apache') !== false) || (strpos($serverSoftware, 'litespeed') !== false));
        if (!$isHtaccessServer) {
            return true;
        }
        $capTests = is_array($capabilityTests)
            ? $capabilityTests
            : RuntimeConfigFoundation::getCapabilityTests($config);
        if (!is_array($capTests)) {
            $capTests = [];
        }
        $htaccessStackProven = (
            isset($capTests['modRewriteWorking']) && ($capTests['modRewriteWorking'] === true) &&
            isset($capTests['passThroughEnvWorking']) && ($capTests['passThroughEnvWorking'] === true)
        );
        return !$htaccessStackProven;
    }

    /**
     * Write the wod-options file when it is needed (see isNeeded());
     * otherwise remove any wod-options files (the current randomized name
     * and the legacy predictable one - the glob covers both), best effort:
     * a failed unlink must not fail the settings save.
     *
     * @param  array       $config
     * @param  array|null  $capabilityTests  Optional override with the exact
     *                                       capability results being used
     *
     * @return boolean   True when the wod side is in its intended state
     *                   (written, or removed/not needed)
     */
    public static function saveIfNeeded($config, $capabilityTests = null)
    {
        if (!self::isNeeded($config, null, $capabilityTests)) {
            $files = @glob(Paths::getConfigDirAbs() . '/wod-options*.json');
            if (is_array($files)) {
                foreach ($files as $file) {
                    @unlink($file);
                }
            }
            return true;
        }
        $options = self::generate($config, $capabilityTests);
        return self::save($options);
    }
}
