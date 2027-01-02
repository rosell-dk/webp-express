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
            // Note: the runtime-config foundation is not part of the config
            // defaults - since #694 it is machine state stored in its own
            // site option (see RuntimeConfigFoundation).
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

        // Capability tests are environment state, stored in the runtime-config
        // foundation (#694), and are not run as a side effect of loading the
        // config: they do HTTP loopback probes. Consumers read the stored
        // results (RuntimeConfigFoundation::getCapabilityTests) or run them
        // explicitly when regenerating the runtime config files. The
        // $forMigration argument is kept for callers that historically
        // suppressed this.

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

    /**
     * Legacy entry point for WodOptions::load().
     *
     * @deprecated Use WodOptions::load()
     */
    public static function loadWodOptions()
    {
        return WodOptions::load();
    }

    /**
     * The paths the .htaccess rules embedded when the runtime config files were
     * last written: the "wod-url-path" the rules point to and the
     * image-roots definitions they were built from.
     *
     * Since #694 both live in the runtime-config foundation. Older config
     * placements are read tolerantly (the nested "paths-used-in-htaccess"
     * entry in the "environment-when-config-was-saved" group, and the
     * legacy config top level, #665).
     *
     * @param  array|mixed  $config   Loaded config
     *
     * @return array|false   The stored set, or false when no placement exists
     */
    public static function getStoredPathsUsedInHtaccess($config)
    {
        return RuntimeConfigFoundation::getStoredPathsUsedInHtaccess($config);
    }

    /**
     * Save the configuration to the database.
     *
     * Does not stamp the runtime-config foundation: only a successful full
     * regeneration of both runtime config files may advance it (#694).
     * Legacy machine-state keys carried by a not-yet-migrated config are
     * moved into the foundation (without overwriting existing values) so
     * they are not lost when stripped from the config.
     *
     * @param  array  $config  The configuration to store
     *
     * @return boolean  Whether the configuration was persisted
     */
    public static function saveConfiguration($config)
    {
        // Preserve legacy machine state carried by a not-yet-migrated
        // config by moving it into the foundation before it is stripped.
        $legacyFoundation = RuntimeConfigFoundation::fromLegacyConfig($config);

        // The runtime-config foundation and capability test results are
        // machine state, not settings (#684/#694): they are no longer stored
        // inside the configuration. Unset every legacy placement here, so a
        // loaded old config does not carry them along stale on every save.
        unset($config['document-root']);
        unset($config['paths-used-in-htaccess']);
        unset($config['environment-when-config-was-saved']);
        unset($config['base-htaccess-on-these-capability-tests']);

        if (count($legacyFoundation) > 0) {
            $existingFoundation = RuntimeConfigFoundation::getFoundation();
            $foundation = ($existingFoundation === false) ? [] : $existingFoundation;
            $changed = false;
            foreach ($legacyFoundation as $key => $value) {
                if (!array_key_exists($key, $foundation)) {
                    $foundation[$key] = $value;
                    $changed = true;
                }
            }
            if ($changed && !RuntimeConfigFoundation::saveFoundation($foundation)) {
                return false;
            }
        }

        // Persist to the database (#283). The legacy config file is
        // no longer written: the migration copies it into the database
        // once (see ConfigToDatabaseMigrator), and a later migration
        // removes the dormant file.
        $success = self::saveConfigToDatabase($config);
        if ($success) {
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
    public static function saveConfigurationFile($config)
    {
        return self::saveConfiguration($config);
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

    /**
     * Legacy entry point for WodOptions::generate().
     *
     * @deprecated Use WodOptions::generate()
     */
    public static function generateWodOptionsFromConfigObj($config, $capabilityTests = null)
    {
        return WodOptions::generate($config, $capabilityTests);
    }

    /**
     * Legacy entry point for WodOptions::save().
     *
     * @deprecated Use WodOptions::save()
     */
    public static function saveWodOptionsFile($options)
    {
        return WodOptions::save($options);
    }

    /**
     * Legacy entry point for WodOptions::isNeeded().
     *
     * @deprecated Use WodOptions::isNeeded()
     */
    public static function isWodOptionsFileNeeded($config, $serverSoftware = null, $capabilityTests = null)
    {
        return WodOptions::isNeeded($config, $serverSoftware, $capabilityTests);
    }

    /**
     * Legacy entry point for WodOptions::saveIfNeeded().
     *
     * @deprecated Use WodOptions::saveIfNeeded()
     */
    public static function saveWodOptionsFileIfNeeded($config, $capabilityTests = null)
    {
        return WodOptions::saveIfNeeded($config, $capabilityTests);
    }

    /**
     * Legacy entry point for RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests().
     *
     * @deprecated Use RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests()
     */
    public static function saveConfigurationAndWodOptionsFailIfNoCapabilityTests($config)
    {
        return RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests($config);
    }

    /**
     * Legacy entry point for RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded().
     *
     * @deprecated Use RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded()
     */
    public static function saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded($config)
    {
        return RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded($config);
    }

    /**
     * Legacy generic name. Keeps the historic no-htaccess contract by
     * delegating to the fail-if-missing variant.
     *
     * @deprecated Use RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests()
     *             or RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded()
     */
    public static function saveConfigurationAndWodOptions($config)
    {
        return RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests($config);
    }

    /**
     * Legacy name for saveConfigurationAndWodOptions().
     *
     * @deprecated Use RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests()
     *             or RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded()
     */
    public static function saveConfigurationFileAndWodOptions($config)
    {
        return RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests($config);
    }

    /**
     * Legacy entry point for RuntimeConfigGenerator::regenerateConfigAndHtaccessFiles().
     *
     * @deprecated Use RuntimeConfigGenerator::regenerateConfigAndHtaccessFiles()
     */
    public static function regenerateConfigAndHtaccessFiles()
    {
        return RuntimeConfigGenerator::regenerateConfigAndHtaccessFiles();
    }

    /**
     * Legacy entry point for RuntimeConfigGenerator::regenerateConfig().
     *
     * @deprecated Use RuntimeConfigGenerator::regenerateConfig()
     */
    public static function regenerateConfig($forceRuleUpdating = false)
    {
        return RuntimeConfigGenerator::regenerateConfig($forceRuleUpdating);
    }

    /**
     * Legacy entry point for RuntimeConfigGenerator::saveConfigurationAndHTAccess().
     *
     * @deprecated Use RuntimeConfigGenerator::saveConfigurationAndHTAccess()
     */
    public static function saveConfigurationAndHTAccess($config, $forceRuleUpdating = false)
    {
        return RuntimeConfigGenerator::saveConfigurationAndHTAccess($config, $forceRuleUpdating);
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
