<?php

namespace WebPExpress;

class Config
{



    /**
     *  @return  array|false   Returns the stored config if there is one and it can be read. Otherwise it returns false
     */
    public static function loadConfig()
    {
        // Primary store: the "webp-express-config" site option (#283).
        $config = self::loadConfigFromDatabase();
        if ($config !== false) {
            return $config;
        }

        // Legacy fallback: configs written by older versions to a config
        // file - including the window between updating the plugin and
        // the migration having copied the config into the database
        // (front-end requests run before the admin-side migration), and
        // pre-CVE-2025-11379 installs that only have the predictable
        // filename. Read-only: renaming files is migration business
        // (see lib/migrate/), never something a read should mutate.
        $config = FileHelper::loadJSONOptions(Paths::getConfigFileName());
        if ($config === false) {
            $config = FileHelper::loadJSONOptions(Paths::getOldConfigFileName());
        }
        return $config;
    }

    /**
     * The main configuration as stored in the database (#283):
     * the "webp-express-config" site option, so there is one shared
     * config for the whole network in both network-activated and
     * per-site-activated multisite - exactly like the legacy file.
     *
     * @return  array|false   The stored config array, or false when the
     *                        database holds none (or something unusable)
     */
    public static function loadConfigFromDatabase()
    {
        $config = get_site_option('webp-express-config', false);
        return is_array($config) ? $config : false;
    }

    /**
     * Persist the main configuration to the database (#283).
     * An unchanged value counts as success: update_site_option()
     * returns false in that case, which is not a failure.
     *
     * @param  array  $config   The configuration to store
     *
     * @return boolean
     */
    public static function saveConfigToDatabase($config)
    {
        $existing = get_site_option('webp-express-config', false);
        if (is_array($existing) && ($existing == $config)) {
            return true;
        }
        return (update_site_option('webp-express-config', $config) !== false);
    }

    /**
     * Is a main configuration stored anywhere - database first, then the
     * legacy file (#283)?
     *
     * @return boolean
     */
    public static function hasStoredConfig()
    {
        if (self::loadConfigFromDatabase() !== false) {
            return true;
        }
        return FileHelper::fileExists(Paths::getConfigFileName())
            || FileHelper::fileExists(Paths::getOldConfigFileName());
    }

    public static function getDefaultConfig($skipQualityAuto = false) {
        if ($skipQualityAuto) {
            $qualityAuto = null;
        } else {
            $qualityAuto = TestRun::isLocalQualityDetectionWorking();
        }

        return [

            'operation-mode' => 'varied-image-responses',

            // general
            'image-types' => 3,
            'destination-folder' => 'separate',
            'destination-extension' => 'append',
            'destination-structure' => (PlatformInfo::isNginx() ? 'doc-root' : 'image-roots'),
            'cache-control' => 'no-header',     /* can be "no-header", "set" or "custom" */
            'cache-control-custom' => 'public, max-age=31536000, stale-while-revalidate=604800, stale-if-error=604800',
            'cache-control-max-age' => 'one-week',
            'cache-control-public' => false,
            'scope' => ['themes', 'uploads'],
            'enable-logging' => false,
            'prevent-using-webps-larger-than-original' => true,

            // redirection rules
            'enable-redirection-to-converter' => true,
            'only-redirect-to-converter-on-cache-miss' => false,
            'only-redirect-to-converter-for-webp-enabled-browsers' => true,
            'do-not-pass-source-in-query-string' => false,      // In 0.13 we can remove this. migration7.php depends on it
            'redirect-to-existing-in-htaccess' => true,
            'forward-query-string' => false,
            'enable-redirection-to-webp-realizer' => true,

            // conversion options
            'jpeg-encoding' => 'auto',
            'jpeg-enable-near-lossless' => true,
            'jpeg-near-lossless' => 60,
            'quality-auto' => $qualityAuto,
            'max-quality' => 80,
            'jpeg-auto-limit-headroom' => 30,
            'quality-specific' => 70,

            'png-encoding' => 'auto',
            'png-enable-near-lossless' => true,
            'png-near-lossless' => 60,
            'png-quality' => 85,
            'alpha-quality' => 80,

            'converters' => [],
            'metadata' => 'none',
            //'log-call-arguments' => true,
            'convert-on-upload' => false,

            // serve options
            'fail' => 'original',
            'success-response' => 'converted',

            // alter html options
            'alter-html' => [
                'enabled' => false,
                'replacement' => 'picture',          // "picture" or "url"
                'hooks' => 'ob',             // "content-hooks" or "ob"
                'only-for-webp-enabled-browsers' => true,     // If true, there will be two HTML versions of each page
                'only-for-webps-that-exists' => false,
                'alter-html-add-picturefill-js' => true,
                'hostname-aliases' => []
            ],

            // web service
            'web-service' => [
                'enabled' => false,
                'whitelist' => [
                    /*[
                    'uid' => '',       // for internal purposes
                    'label' => '',     // ie website name. It is just for display
                    'ip' => '',        // restrict to these ips. * pattern is allowed.
                    'api-key' => '',   // Api key for the entry. Not neccessarily unique for the entry
                    //'quota' => 60
                    ]
                    */
                ]
            ]
            // Note: the environment snapshot is not part of the config
            // defaults - since #684 it is machine state stored in its
            // own site option (see EnvironmentCheck).
        ];
    }

    /**
     *   Apply operation mode (set the hidden defaults that comes along with the mode)
     *   @return An altered configuration array
     */
    public static function applyOperationMode($config)
    {
        if (!isset($config['operation-mode'])) {
            $config['operation-mode'] = 'varied-image-responses';
        }

        if ($config['operation-mode'] == 'varied-image-responses') {
            $config = array_merge($config, [
                //'redirect-to-existing-in-htaccess' => true,   // this can now be configured, so do not apply
                //'enable-redirection-to-converter' => true,  // this can now be configured, so do not apply
                'only-redirect-to-converter-for-webp-enabled-browsers' => true,
                'only-redirect-to-converter-on-cache-miss' => false,
                'do-not-pass-source-in-query-string' => true,       // Will be removed in 0.13
                'fail' => 'original',
                'success-response' => 'converted',
            ]);
        } elseif ($config['operation-mode'] == 'cdn-friendly') {
            $config = array_merge($config, [
                'redirect-to-existing-in-htaccess' => false,
                'enable-redirection-to-converter' => false,
                /*
                'only-redirect-to-converter-for-webp-enabled-browsers' => false,
                'only-redirect-to-converter-on-cache-miss' => true,
                */
                'do-not-pass-source-in-query-string' => true,       // Will be removed in 0.13
                'fail' => 'original',
                'success-response' => 'original',
                // cache-control => 'no-header' (we do not need this, as it is not important what it is set to in cdn-friendly mode, and we dont the value to be lost when switching operation mode)
            ]);
        } elseif ($config['operation-mode'] == 'no-conversion') {

            // TODO: Go through these...

            $config = array_merge($config, [
                'enable-redirection-to-converter' => false,
                'destination-folder' => 'mingled',
                'enable-redirection-to-webp-realizer' => false,
            ]);
            $config['alter-html']['only-for-webps-that-exists'] = true;
            $config['web-service']['enabled'] = false;
            $config['scope'] = ['uploads'];

        }

        return $config;
    }

    /**
     *  Fix config.
     *
     *  Among other things, the config is merged with default config, to ensure all options are present
     *
     */
    public static function fix($config, $checkQualityDetection = true, $forMigration = false)
    {
        if ($config === false) {
            $config = self::getDefaultConfig(!$checkQualityDetection);
        } else {
            if ($checkQualityDetection) {
                if (isset($config['quality-auto']) && ($config['quality-auto'])) {
                    $qualityDetectionWorking = TestRun::isLocalQualityDetectionWorking();
                    if (!TestRun::isLocalQualityDetectionWorking()) {
                        $config['quality-auto'] = false;
                    }
                }
            }
            $defaultConfig = self::getDefaultConfig(true);
            $config = array_merge($defaultConfig, $config);

            // Make sure new defaults below "alter-html" are added into the existing array
            // (note that this will not remove old unused properties, if some key should become obsolete)
            $config['alter-html'] = array_replace_recursive($defaultConfig['alter-html'], $config['alter-html']);

        }

        // Capability tests are environment state, stored in the environment
        // snapshot (#684), and are not run as a side effect of loading the
        // config: they do HTTP loopback probes. Consumers read the stored
        // results (HTAccessCapabilityResults::getStoredResults) or run them
        // explicitly when regenerating the generated files. The $forMigration
        // argument is kept for callers that historically suppressed this.

        // Apparently, migrate7 did not fix old "operation-mode" values for all.
        // So fix here
        if ($config['operation-mode'] == 'just-redirect') {
            $config['operation-mode'] = 'no-conversion';
        }
        if ($config['operation-mode'] == 'no-varied-responses') {
            $config['operation-mode'] = 'cdn-friendly';
        }
        if ($config['operation-mode'] == 'varied-responses') {
            $config['operation-mode'] = 'varied-image-responses';
        }

        // In case doc root no longer can be used, use image-roots
        // Or? No, changing here will not fix it for WebPOnDemand.php.
        // An invalid setting requires that config is saved again and .htaccess files regenerated.
        /*
        if (($config['operation-mode'] == 'doc-root') && (!Paths::canUseDocRootForRelPaths())) {
            $config['destination-structure'] = 'image-roots';
        }*/

        $config = self::applyOperationMode($config);

        // Fix scope: Remove invalid and put in correct order
        $fixedScope = [];
        foreach (Paths::getImageRootIds() as $rootId) {
            if (in_array($rootId, $config['scope'])) {
                $fixedScope[] = $rootId;
            }
        }
        $config['scope'] = $fixedScope;

        if (!isset($config['web-service'])) {
            $config['web-service'] = [
                'enabled' => false
            ];
        }
        if (!is_array($config['web-service']['whitelist'])) {
            $config['web-service']['whitelist'] = [];
        }
        // remove whitelist entries without required fields (label, ip)
        $config['web-service']['whitelist'] = array_filter($config['web-service']['whitelist'], function($var) {
            return (isset($var['label']) && (isset($var['ip'])));
        });

        if (($config['cache-control'] == 'set') && ($config['cache-control-max-age'] == '')) {
            $config['cache-control-max-age'] = 'one-week';
        }

        /*if (is_null($config['alter-html']['hostname-aliases'])) {
            $config['alter-html']['hostname-aliases'] = [];
        }*/

        if (!is_array($config['converters'])) {
            $config['converters'] = [];
        }

        if (count($config['converters']) > 0) {
            // merge missing converters in
            $config['converters'] = ConvertersHelper::mergeConverters(
                $config['converters'],
                ConvertersHelper::$defaultConverters
            );
        } else {
            // This is first time visit!
            $config['converters'] = ConvertersHelper::$defaultConverters;
        }

        // Drop expired/invalid temporary pauses (#687)
        foreach ($config['converters'] as &$converter) {
            if (isset($converter['paused-until']) &&
                (!is_numeric($converter['paused-until']) || ((int) $converter['paused-until'] <= time()))) {
                unset($converter['paused-until']);
            }
        }
        unset($converter);


        return $config;
    }


    /**
     * Run the .htaccess capability tests (HTTP loopback probes) and return
     * the results. Does not store anything by itself.
     *
     * @return array
     */
    public static function runCapabilityTests()
    {
        return [
            'passThroughHeaderWorking' => HTAccessCapabilityTestRunner::passThroughHeaderWorking(),
            'passThroughEnvWorking' => HTAccessCapabilityTestRunner::passThroughEnvWorking(),
            // Stored since the conditional wod-options file (#283):
            // positive proof, together with the env passthrough probe,
            // that the .htaccess serving stack actually runs.
            'modRewriteWorking' => HTAccessCapabilityTestRunner::modRewriteWorking(),
            'modHeaderWorking' => HTAccessCapabilityTestRunner::modHeaderWorking(),
            //'grantAllAllowed' => HTAccessCapabilityTestRunner::grantAllAllowed(),
            'canRunTestScriptInWOD' => HTAccessCapabilityTestRunner::canRunTestScriptInWOD(),
            'canRunTestScriptInWOD2' => HTAccessCapabilityTestRunner::canRunTestScriptInWOD2(),
        ];
    }

    /**
     *   Loads Config (if available), fills in the rest with defaults
     *   also applies operation mode.
     *   If config is not saved yet, the default config will be returned
     */
    public static function loadConfigAndFix($checkQualityDetection = true)
    {
        // PS: Yes, loadConfig may return false. "fix" handles this by returning default config
        return self::fix(Config::loadConfig(), $checkQualityDetection);
    }

    /**
     * Run a fresh test on all converters and update their statuses in the config.
     *
     * @param  object  config to be updated
     * @return object  Updated config
     */
    public static function updateConverterStatusWithFreshTest($config) {
        // Test converters
        $testResult = TestRun::getConverterStatus();

        // Set "working" and "error" properties
        if ($testResult) {
            foreach ($config['converters'] as &$converter) {
                $converterId = $converter['converter'];
                $hasError = isset($testResult['errors'][$converterId]);
                $hasWarning = isset($testResult['warnings'][$converterId]);
                $working = !$hasError;

                /*
                Don't print this stuff here. It can end up in the head tag.
                TODO: Move it somewhere
                if (isset($converter['working']) && ($converter['working'] != $working)) {

                    // TODO: webpexpress_converterName($converterId)
                    if ($working) {
                        Messenger::printMessage(
                            'info',
                            'Hurray! - The <i>' . $converterId . '</i> conversion method is working now!'
                        );
                    } else {
                        Messenger::printMessage(
                            'warning',
                            'Sad news. The <i>' . $converterId . '</i> conversion method is not working anymore. What happened?'
                        );
                    }
                }
                */
                $converter['working'] = $working;
                if ($hasError) {
                    $error = $testResult['errors'][$converterId];
                    if ($converterId == 'wpc') {
                        if (preg_match('/Missing URL/', $error)) {
                            $error = 'Not configured';
                        }
                        if ($error == 'No remote host has been set up') {
                            $error = 'Not configured';
                        }

                        if (preg_match('/cloud service is not enabled/', $error)) {
                            $error = 'The server is not enabled. Click the "Enable web service" on WebP Express settings on the site you are trying to connect to.';
                        }
                    }
                    $converter['error'] = $error;
                } else {
                    unset($converter['error']);
                }
                if ($hasWarning) {
                    $converter['warnings'] = $testResult['warnings'][$converterId];
                }
            }
        }
        return $config;
    }


    public static $configForOptionsPage = null;     // cache the result (called twice, - also in enqueue_scripts)
    public static function getConfigForOptionsPage()
    {
        if (isset(self::$configForOptionsPage)) {
            return self::$configForOptionsPage;
        }


        $config = self::loadConfigAndFix();

        // Remove keys in whitelist (so they cannot easily be picked up by examining the html)
        foreach ($config['web-service']['whitelist'] as &$whitelistEntry) {
            unset($whitelistEntry['api-key']);
        }

        // Remove keys from WPC converters
        foreach ($config['converters'] as &$converter) {
            if (isset($converter['converter']) && ($converter['converter'] == 'wpc')) {
                if (isset($converter['options']['api-key'])) {
                    if ($converter['options']['api-key'] != '') {
                        $converter['options']['_api-key-non-empty'] = true;
                    }
                    unset($converter['options']['api-key']);
                }
            }
        }

        if ($config['operation-mode'] != 'no-conversion') {
            $config = self::updateConverterStatusWithFreshTest($config);
        }

        self::$configForOptionsPage = $config;  // cache the result
        return $config;
    }

    /**
     * Legacy name for hasStoredConfig(): the config may live in the
     * database (#283), not necessarily in a file. Kept so existing
     * callers keep working.
     */
    public static function isConfigFileThere()
    {
        return self::hasStoredConfig();
    }

    public static function isConfigFileThereAndOk()
    {
        return (self::loadConfig() !== false);
    }

    public static function loadWodOptions()
    {
        $options = FileHelper::loadJSONOptions(Paths::getWodOptionsFileName());
        if ($options === false) {
            // Pre-CVE-2025-11379 window (see loadConfig()): the
            // migration renames this file, but a read before it ran
            // should still find the predictable legacy name.
            $options = FileHelper::loadJSONOptions(Paths::getOldWodOptionsFileName());
        }
        return $options;
    }

    /**
     * The paths the .htaccess rules embedded when the generated files were
     * last written: the "wod-url-path" the rules point to and the
     * image-roots definitions they were built from.
     *
     * Since #684 both live directly in the environment snapshot option
     * ("wod-url-path" at the top level, "image-roots" already part of the
     * snapshot). Older placements are read tolerantly: the nested
     * "paths-used-in-htaccess" entry in the snapshot option or in the
     * "environment-when-config-was-saved" group, and the legacy config top
     * level (#665).
     *
     * @param  array|mixed  $config   Loaded config
     *
     * @return array|false   The stored set, or false when no placement exists
     */
    public static function getStoredPathsUsedInHtaccess($config)
    {
        $snapshot = EnvironmentCheck::getStoredEnvironmentSnapshot();
        if ($snapshot !== false) {
            if (isset($snapshot[EnvironmentCheck::WOD_URL_PATH_KEY])) {
                $stored = [
                    'wod-url-path' => $snapshot[EnvironmentCheck::WOD_URL_PATH_KEY],
                ];
                if (isset($snapshot['image-roots']) && is_array($snapshot['image-roots'])) {
                    $stored['image-roots'] = $snapshot['image-roots'];
                }
                return $stored;
            }
            if (isset($snapshot['paths-used-in-htaccess']) && is_array($snapshot['paths-used-in-htaccess'])) {
                return $snapshot['paths-used-in-htaccess'];
            }
        }
        if (!is_array($config)) {
            return false;
        }
        if (isset($config['environment-when-config-was-saved']['paths-used-in-htaccess']) &&
            is_array($config['environment-when-config-was-saved']['paths-used-in-htaccess'])) {
            return $config['environment-when-config-was-saved']['paths-used-in-htaccess'];
        }
        if (isset($config['paths-used-in-htaccess']) && is_array($config['paths-used-in-htaccess'])) {
            return $config['paths-used-in-htaccess'];
        }
        return false;
    }

    /**
     * Save configuration (and its environment snapshot) to the database.
     *
     * @param  array       $config            The configuration to store
     * @param  array|null  $htaccessResults   Freshly run capability test
     *                                        results to store in their own
     *                                        option (#690, best effort; null
     *                                        keeps the stored results)
     */
    public static function saveConfiguration($config, $htaccessResults = null)
    {
        // The environment snapshot and capability test results are machine
        // state, not settings (#684): they are no longer stored inside the
        // configuration. Unset every legacy placement here, so a loaded old
        // config does not carry them along stale on every save.
        unset($config['document-root']);
        unset($config['paths-used-in-htaccess']);
        unset($config['environment-when-config-was-saved']);

        // A config that predates the extraction may still carry capability
        // test results (in memory or from a not-yet-migrated store). Move
        // them into their own option (#690) instead of writing them into
        // the config.
        $legacyHtaccessResults = null;
        if (isset($config['base-htaccess-on-these-capability-tests']) &&
            is_array($config['base-htaccess-on-these-capability-tests'])) {
            $legacyHtaccessResults = $config['base-htaccess-on-these-capability-tests'];
        }
        unset($config['base-htaccess-on-these-capability-tests']);

        // Stamp the environment snapshot (including the image roots and
        // the wod URL path the generated rules embed, #665/#684) so that
        // drift can be detected later (#659). This is the single place it
        // is written - the environment comparison and the regeneration
        // recovery both rely on it reflecting when the generated files were
        // written.
        $environment = EnvironmentCheck::getEnvironmentSnapshot();

        // Persist to the database (#283). The legacy config file is
        // no longer written: the migration copies it into the database
        // once (see ConfigToDatabaseMigrator), and a later migration
        // removes the dormant file.
        $previousConfig = self::loadConfigFromDatabase();
        $success = self::saveConfigToDatabase($config);
        if ($success && !EnvironmentCheck::saveEnvironmentSnapshot($environment)) {
            // Do not leave the new config active without the matching
            // environment snapshot (the rules are only regenerated after
            // this returns true): roll the config back so config and
            // snapshot stay consistent, and report the failure (#683).
            if ($previousConfig !== false) {
                self::saveConfigToDatabase($previousConfig);
            } elseif (function_exists('delete_site_option')) {
                delete_site_option('webp-express-config');
            }
            $success = false;
        }
        if ($success) {
            // Store the capability test results in their own option (#690).
            // Best effort: a failed write here does not fail the save - the
            // previously stored results remain in effect and the tests are
            // simply re-run on a later regeneration if they are missing.
            // A legacy in-config value is only adopted when nothing is
            // stored yet (it may be older than the stored results).
            if (is_array($htaccessResults)) {
                HTAccessCapabilityResults::saveResults($htaccessResults);
            } elseif ($legacyHtaccessResults !== null &&
                HTAccessCapabilityResults::getStoredResults() === false) {
                HTAccessCapabilityResults::saveResults($legacyHtaccessResults);
            }
            State::setState('configured', true);
            // No alter-html mirrors to update anymore (#668): the front-end
            // reads the grouped config from the site option directly.
        }

        return $success;
    }

    /**
     * Legacy name for saveConfiguration(): the configuration no longer
     * lives in a file (#684).
     *
     * @deprecated Use saveConfiguration()
     */
    public static function saveConfigurationFile($config, $htaccessResults = null)
    {
        return self::saveConfiguration($config, $htaccessResults);
    }

    public static function getCacheControlHeader($config) {
        $cacheControl = $config['cache-control'];
        switch ($cacheControl) {
            case 'custom':
                return $config['cache-control-custom'];
            case 'no-header':
                return '';
            default:
                $public = (isset($config['cache-control-public']) ? $config['cache-control-public'] : true);
                $maxAge = (isset($config['cache-control-max-age']) ? $config['cache-control-max-age'] : $cacheControl);
                $maxAgeOptions = [
                    '' => 'max-age=604800',      // it has happened, but I don't think it can happen again...
                    'one-second' => 'max-age=1',
                    'one-minute' => 'max-age=60',
                    'one-hour' => 'max-age=3600',
                    'one-day' => 'max-age=86400',
                    'one-week' => 'max-age=604800',
                    'one-month' => 'max-age=2592000',
                    'one-year' => 'max-age=31536000',
                ];
                return ($public ? 'public, ' : 'private, ') . $maxAgeOptions[$maxAge];
        }

    }

    public static function generateWodOptionsFromConfigObj($config)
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
            unset ($c['id']);
            unset($c['working']);
            unset($c['error']);
            // Temporary pauses are signalled to the standalone scripts via
            // the flags folder, not via wod-options (#687).
            unset($c['paused-until']);

            if (isset($c['options']['quality']) && ($c['options']['quality'] == 'inherit')) {
                unset ($c['options']['quality']);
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
            $serve['serve-image']['cache-control-header'] = self::getCacheControlHeader($config);
            $serve['serve-image']['headers']['cache-control'] = true;
            $serve['serve-image']['headers']['expires'] = true;
        }
        $serve['fail'] = $config['fail'];


        // WOD options
        // -------------
        $capTests = HTAccessCapabilityResults::getStoredResults($config);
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
            // key from the generated wod-options file (#684).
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

    public static function saveWodOptionsFile($options)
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
     *
     * @return boolean
     */
    public static function isWodOptionsFileNeeded($config, $serverSoftware = null)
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
        $capTests = HTAccessCapabilityResults::getStoredResults($config);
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
     * Write the wod-options file when it is needed (see
     * isWodOptionsFileNeeded()); otherwise remove any wod-options
     * files (the current randomized name and the legacy predictable
     * one - the glob covers both), best effort: a failed unlink must
     * not fail the settings save.
     *
     * @return boolean   True when the wod side is in its intended state
     *                   (written, or removed/not needed)
     */
    public static function saveWodOptionsFileIfNeeded($config)
    {
        if (!self::isWodOptionsFileNeeded($config)) {
            $files = @glob(Paths::getConfigDirAbs() . '/wod-options*.json');
            if (is_array($files)) {
                foreach ($files as $file) {
                    @unlink($file);
                }
            }
            return true;
        }
        $options = self::generateWodOptionsFromConfigObj($config);
        return self::saveWodOptionsFile($options);
    }


    /**
     *  Save both configuration files, but do not update htaccess
     *  Returns success (boolean)
     */
    public static function saveConfigurationAndWodOptions($config)
    {
        $storedCapabilityTests = HTAccessCapabilityResults::getStoredResults($config);
        $capabilityTests = null;
        if ($storedCapabilityTests === false) {
            $capabilityTests = self::runCapabilityTests();
        }
        if (!(self::saveConfiguration($config, $capabilityTests))) {
            return false;
        }
        return self::saveWodOptionsFileIfNeeded($config);
    }

    /**
     * Legacy name for saveConfigurationAndWodOptions().
     *
     * @deprecated Use saveConfigurationAndWodOptions()
     */
    public static function saveConfigurationFileAndWodOptions($config)
    {
        return self::saveConfigurationAndWodOptions($config);
    }

    /**
     * Regenerate config and .htaccess files
     *
     * It will only happen if a configuration has been stored. So the method is meant for updating - ie upon migration.
     * It updates:
     * - the stored configuration (database, #283) and the wod options file - and ensures that capability tests have been run
     * - autoloaded options (such as alter html options)
     * - .htaccess files (all)
     *
     * @return  array|void   The result of Config::saveConfigurationAndHTAccess(), or nothing
     *                       when there was no stored configuration to regenerate from.
     */
    public static function regenerateConfigAndHtaccessFiles() {
        $result = self::regenerateConfig(true);
        // A completed regeneration fulfils any pending post-migration
        // regeneration request, whichever path (next admin request or
        // the cron backstop) performed it (#683).
        $failed = (is_array($result) && empty($result['saved-both-config']));
        if (!$failed) {
            require_once dirname(__DIR__) . '/migrate/MigrationRegenerator.php';
            MigrationRegenerator::clearPendingRegeneration();
        }
        return $result;
    }

    /**
     * Regenerate config and .htaccess files
     *
     * It will only happen if a configuration has been stored. So the method is meant for updating - ie upon migration.
     * It updates:
     * - the stored configuration (database, #283) and the wod options file - and ensures that capability tests have been run
     * - autoloaded options (such as alter html options)
     * - .htaccess files - but only if needed due to configuration changes
     *
     * The environment snapshot gets a fresh stamp (by the save funnel,
     * into its own site option since #684), so a regeneration also
     * resolves drift (#659).
     *
     * @return  array|void   The result of Config::saveConfigurationAndHTAccess(), or nothing
     *                       when there was no stored configuration to regenerate from.
     */
    public static function regenerateConfig($forceRuleUpdating = false) {
        if (!self::hasStoredConfig()) {
            return;
        }
        $config = self::loadConfig();
        $config = self::fix($config, false);    // fix. We do not need examining if quality detection is working
        if ($config === false) {
            return;
        }
        return self::saveConfigurationAndHTAccess($config, $forceRuleUpdating);
    }

    /**
     *
     *  $rewriteRulesNeedsUpdate:
     */
    public static function saveConfigurationAndHTAccess($config, $forceRuleUpdating = false)
    {
        // Important to do this check before saving config, because the method
        // compares against existing config.

        if ($forceRuleUpdating) {
            $rewriteRulesNeedsUpdate = true;
        } else {
            $rewriteRulesNeedsUpdate = HTAccessRules::doesRewriteRulesNeedUpdate($config);
        }

        $storedCapabilityTests = HTAccessCapabilityResults::getStoredResults($config);
        $capabilityTests = null;
        if ($storedCapabilityTests === false || $rewriteRulesNeedsUpdate) {
            $capabilityTests = self::runCapabilityTests();
        }

        if (self::saveConfiguration($config, $capabilityTests)) {
            if (self::saveWodOptionsFileIfNeeded($config)) {
                if ($rewriteRulesNeedsUpdate) {
                    $rulesResult = HTAccess::saveRules($config, false);
                    return [
                        'saved-both-config' => true,
                        'saved-main-config' => true,
                        'rules-needed-update' => true,
                        'htaccess-result' => $rulesResult
                    ];
                }
                else {
                    $rulesResult = HTAccess::saveRules($config, false);
                    return [
                        'saved-both-config' => true,
                        'saved-main-config' => true,
                        'rules-needed-update' => false,
                        'htaccess-result' => $rulesResult
                    ];
                }
            } else {
                return [
                    'saved-both-config' => false,
                    'saved-main-config' => true,
                ];
            }
        } else {
            return [
                'saved-both-config' => false,
                'saved-main-config' => false,
            ];
        }
    }

    public static function getConverterByName($config, $converterName)
    {
        foreach ($config['converters'] as $i => $converter) {
            if ($converter['converter'] == $converterName) {
                return $converter;
            }
        }
    }

}
