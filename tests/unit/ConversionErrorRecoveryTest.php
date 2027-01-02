<?php

namespace {
    /*
     * Minimal WordPress stubs for the config save funnel and flag consumer
     * (#687). Mirrors ConfigDatabaseStorageTest so test file load order does
     * not change their semantics.
     */
    if (!function_exists('is_multisite')) {
        function is_multisite()
        {
            return false;
        }
    }
    if (!function_exists('get_site_option')) {
        function get_site_option($option, $default = false)
        {
            return isset($GLOBALS['we_test_site_options'][$option]) ? $GLOBALS['we_test_site_options'][$option] : $default;
        }
    }
    if (!function_exists('update_site_option')) {
        function update_site_option($option, $value)
        {
            if (!empty($GLOBALS['we_test_fail_site_option_update'])
                && $GLOBALS['we_test_fail_site_option_update'] === $option) {
                return false;
            }
            if (isset($GLOBALS['we_test_site_options'][$option]) && $GLOBALS['we_test_site_options'][$option] === $value) {
                return false;
            }
            $GLOBALS['we_test_site_options'][$option] = $value;
            return true;
        }
    }
    if (!function_exists('delete_site_option')) {
        function delete_site_option($option)
        {
            unset($GLOBALS['we_test_site_options'][$option]);
            return true;
        }
    }
    if (!function_exists('get_option')) {
        function get_option($option, $default = false)
        {
            return isset($GLOBALS['we_test_options'][$option]) ? $GLOBALS['we_test_options'][$option] : $default;
        }
    }
    if (!function_exists('update_option')) {
        function update_option($option, $value, $autoload = null)
        {
            $GLOBALS['we_test_options'][$option] = $value;
            return true;
        }
    }
    if (!function_exists('delete_option')) {
        function delete_option($option)
        {
            unset($GLOBALS['we_test_options'][$option]);
            return true;
        }
    }
    if (!function_exists('wp_mkdir_p')) {
        function wp_mkdir_p($dir)
        {
            return @mkdir($dir, 0777, true) || is_dir($dir);
        }
    }
    if (!function_exists('trailingslashit')) {
        function trailingslashit($string)
        {
            return rtrim($string, '/\\') . '/';
        }
    }
    if (!function_exists('untrailingslashit')) {
        function untrailingslashit($string)
        {
            return rtrim($string, '/\\');
        }
    }
    if (!function_exists('wp_upload_dir')) {
        function wp_upload_dir($time = null, $create_dir = true)
        {
            $contentDir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : sys_get_temp_dir();
            return [
                'basedir' => $contentDir . '/uploads',
                'baseurl' => 'http://example.com/wp-content/uploads',
            ];
        }
    }
    if (!function_exists('get_home_path')) {
        function get_home_path()
        {
            return defined('ABSPATH') ? ABSPATH : sys_get_temp_dir();
        }
    }
    if (!function_exists('content_url')) {
        function content_url($path = '')
        {
            return 'http://example.com/wp-content' . $path;
        }
    }
    if (!function_exists('plugins_url')) {
        function plugins_url($path = '', $plugin = '')
        {
            return 'http://example.com/wp-content/plugins/webp-express' . $path;
        }
    }
    if (!function_exists('home_url')) {
        function home_url($path = '')
        {
            return 'http://example.com' . $path;
        }
    }
}

namespace WebPExpressTests {

    use PHPUnit\Framework\TestCase;
    use WebPExpress\Config;
    use WebPExpress\ConversionErrorRecovery;
    use WebPExpress\FileHelper;
    use WebPExpress\Flags;
    use WebPExpress\Paths;
    use WebPExpress\WodOptions;

    /**
     * #687: marker flags planted by the standalone scripts, and the
     * WordPress-side diagnosis/self-heal.
     */
    class ConversionErrorRecoveryTest extends TestCase
    {
        private function makeTempContentDir()
        {
            $dir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-convflags-' . uniqid();
            mkdir($dir, 0777, true);
            return $dir;
        }

        private function ewwwConfig($options, $extra = [])
        {
            $ewww = array_merge([
                'converter' => 'ewww',
                'options' => $options,
            ], $extra);
            return [
                'converters' => [
                    ['converter' => 'gd', 'options' => []],
                    $ewww,
                ],
            ];
        }

        private function getEwwwConverter($config)
        {
            foreach ($config['converters'] as $converter) {
                if (isset($converter['converter']) && $converter['converter'] == 'ewww') {
                    return $converter;
                }
            }
            return false;
        }

        private function getConverterById($config, $id)
        {
            foreach ($config['converters'] as $converter) {
                if (isset($converter['converter']) && $converter['converter'] == $id) {
                    return $converter;
                }
            }
            return false;
        }

        private function plantAndProcess($flagName, $contentDir, $services = [], $times = 1)
        {
            $last = false;
            for ($i = 0; $i < $times; $i++) {
                $this->assertTrue(Flags::plant($flagName, $contentDir));
                $last = ConversionErrorRecovery::processFlagsIfExists($contentDir, $services);
            }
            return $last;
        }

        // ---------------------------------------------------------------
        //  Flag storage
        // ---------------------------------------------------------------

        public function testPlantCreatesEmptyMarkerInFlagsFolder()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                $this->assertFalse(Flags::hasAny($contentDir));
                $this->assertTrue(Flags::plant(Flags::PLATFORM_CHANGE, $contentDir));

                $flagFile = $contentDir . '/flags/to-wordpress/platform-change.flag';
                $this->assertSame($flagFile, Flags::getFlagFileName(Flags::PLATFORM_CHANGE, $contentDir));
                $this->assertFileExists($flagFile);
                $this->assertSame('', file_get_contents($flagFile));
                $this->assertTrue(Flags::exists(Flags::PLATFORM_CHANGE, $contentDir));
                $this->assertTrue(Flags::hasAny($contentDir));
                $this->assertSame([Flags::PLATFORM_CHANGE], Flags::getPresent($contentDir));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testTakeClearsFlagAndIsIdempotent()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                $this->assertTrue(Flags::plant(Flags::CONVERSION_FAILURE, $contentDir));
                $this->assertTrue(Flags::plant(Flags::CONVERSION_FAILURE, $contentDir));
                $this->assertTrue(Flags::exists(Flags::CONVERSION_FAILURE, $contentDir));

                $this->assertTrue(Flags::take(Flags::CONVERSION_FAILURE, $contentDir));
                $this->assertFalse(Flags::exists(Flags::CONVERSION_FAILURE, $contentDir));
                $this->assertFalse(Flags::take(Flags::CONVERSION_FAILURE, $contentDir));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testGetPresentIgnoresNonFlagFiles()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                mkdir($contentDir . '/flags/to-wordpress', 0777, true);
                file_put_contents($contentDir . '/flags/to-wordpress/index.php', '<?php');
                $this->assertFalse(Flags::hasAny($contentDir));

                Flags::plant(Flags::EWWW_FAILED, $contentDir);
                $this->assertSame([Flags::EWWW_FAILED], Flags::getPresent($contentDir));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testSetEwwwPausedUntilWritesTimestampedMarkerAndClearsOld()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                $now = 1000000;
                $until1 = $now + 3600;
                $until2 = $now + 7200;

                $this->assertTrue(Flags::setEwwwPausedUntil($contentDir, $until1, $now));
                $marker1 = $contentDir . '/flags/to-standalone/ewww-paused-until-' . $until1 . '.flag';
                $this->assertFileExists($marker1);
                $this->assertSame('', file_get_contents($marker1));
                $this->assertTrue(Flags::isEwwwPaused($contentDir, $now));
                $this->assertFalse(Flags::isEwwwPaused($contentDir, $until1));

                // Planting a new pause replaces the old marker.
                $this->assertTrue(Flags::setEwwwPausedUntil($contentDir, $until2, $now));
                $this->assertFileDoesNotExist($marker1);
                $this->assertFileExists($contentDir . '/flags/to-standalone/ewww-paused-until-' . $until2 . '.flag');

                // Clearing removes all pause markers.
                $this->assertTrue(Flags::setEwwwPausedUntil($contentDir, 0, $now));
                $this->assertFalse(Flags::isEwwwPaused($contentDir, $now));
                $this->assertSame([], Flags::getPresent($contentDir, Flags::TO_STANDALONE));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testIsEwwwPausedIgnoresExpiredMarkers()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                $now = 1000000;
                Flags::setEwwwPausedUntil($contentDir, $now - 1, $now - 100);
                $this->assertFalse(Flags::isEwwwPaused($contentDir, $now));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testPlantRejectsUnsafeFlagNames()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                $this->assertFalse(Flags::getFlagFileName('../evil', $contentDir));
                $this->assertFalse(Flags::plant('../evil', $contentDir));
                $this->assertArrayNotHasKey('flags', scandir($contentDir));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        // ---------------------------------------------------------------
        //  Pure diagnosis/self-heal policy
        // ---------------------------------------------------------------

        public function testPauseEwwwSetsPausedUntilWithoutChangingKeysOrDeactivating()
        {
            $config = $this->ewwwConfig([
                'api-key' => 'primary',
                'api-key-2' => 'backup',
            ]);
            $now = 1000000;
            $outcome = ConversionErrorRecovery::pauseEwwwInConfig($config, $now);
            $ewww = $this->getEwwwConverter($outcome['config']);

            $this->assertSame('primary', $ewww['options']['api-key']);
            $this->assertSame('backup', $ewww['options']['api-key-2']);
            $this->assertArrayNotHasKey('deactivated', $ewww);
            $this->assertSame($now + ConversionErrorRecovery::EWWW_PAUSE_SECONDS, $ewww['paused-until']);
            $this->assertTrue($outcome['result']['ewww-failed']);
            $this->assertSame(['ewww'], $outcome['result']['paused-converters']);
        }

        public function testPauseEwwwIsNoOpWhenAlreadyPausedOrDeactivated()
        {
            $alreadyPaused = $this->ewwwConfig(['api-key' => 'k'], [
                'paused-until' => 2000000,
            ]);
            $now = 1000000;
            $outcome = ConversionErrorRecovery::pauseEwwwInConfig($alreadyPaused, $now);
            $this->assertSame($alreadyPaused, $outcome['config']);
            $this->assertFalse($outcome['result']['ewww-failed']);

            $deactivated = $this->ewwwConfig(['api-key' => 'k'], [
                'deactivated' => true,
            ]);
            $outcome = ConversionErrorRecovery::pauseEwwwInConfig($deactivated, $now);
            $this->assertSame($deactivated, $outcome['config']);
            $this->assertFalse($outcome['result']['ewww-failed']);
        }

        public function testConverterProbeDoesNotDeactivateFailingConverters()
        {
            $config = [
                'converters' => [
                    ['converter' => 'cwebp', 'options' => []],
                    ['converter' => 'gd', 'options' => []],
                    ['converter' => 'ewww', 'options' => [], 'deactivated' => true],
                ],
            ];
            $outcome = ConversionErrorRecovery::evaluateConverterProbe($config, [
                'cwebp' => 'binary missing',
                'ewww' => 'already deactivated',
            ]);

            $this->assertSame($config, $outcome['config']);
            $cwebp = $this->getConverterById($outcome['config'], 'cwebp');
            $this->assertArrayNotHasKey('deactivated', $cwebp);
            $this->assertSame(['cwebp'], $outcome['result']['failed-converters']);
            $this->assertTrue($outcome['result']['any-converter-passed']);
        }

        public function testConverterProbeFailsClosedOnInvalidConfig()
        {
            $outcome = ConversionErrorRecovery::evaluateConverterProbe([], []);
            $this->assertFalse($outcome['result']['any-converter-passed']);
        }

        public function testConverterProbeReportsNoPassingConverterWhenAllActiveFail()
        {
            $config = [
                'converters' => [
                    ['converter' => 'cwebp', 'options' => []],
                    ['converter' => 'gd', 'options' => [], 'paused-until' => time() + 3600],
                ],
            ];
            $outcome = ConversionErrorRecovery::evaluateConverterProbe($config, [
                'cwebp' => 'binary missing',
            ]);

            $this->assertSame($config, $outcome['config']);
            $this->assertSame(['cwebp'], $outcome['result']['failed-converters']);
            $this->assertFalse($outcome['result']['any-converter-passed']);
        }

        public function testPausedConverterIsFilteredOutOfStacks()
        {
            $converters = [
                ['converter' => 'cwebp', 'options' => []],
                ['converter' => 'ewww', 'options' => ['api-key' => 'x'], 'paused-until' => 1000000 + 3600],
            ];
            $this->assertTrue(\WebPExpress\ConvertersHelper::isPaused($converters[1], 1000000));
            $this->assertFalse(\WebPExpress\ConvertersHelper::isPaused($converters[1], 1000000 + 3600));

            $filtered = \WebPExpress\ConvertersHelper::filterOutPaused($converters, 1000000);
            $this->assertCount(1, $filtered);
            $this->assertSame('cwebp', $filtered[0]['converter']);

            // Once the pause expires, the converter returns automatically
            $after = \WebPExpress\ConvertersHelper::filterOutPaused($converters, 1000000 + 3600);
            $this->assertCount(2, $after);
            $this->assertArrayNotHasKey('paused-until', $after[1]);
        }

        public function testDisableDeliveryAlsoStopsAlterHtmlReferencingMissingWebps()
        {
            $config = [
                'enable-redirection-to-converter' => true,
                'enable-redirection-to-webp-realizer' => true,
                'redirect-to-existing-in-htaccess' => true,
                'alter-html' => [
                    'enabled' => true,
                    'only-for-webps-that-exists' => false,
                ],
            ];
            $updated = ConversionErrorRecovery::disableDeliveryInConfig($config);
            $this->assertFalse($updated['enable-redirection-to-converter']);
            $this->assertFalse($updated['enable-redirection-to-webp-realizer']);
            $this->assertTrue($updated['redirect-to-existing-in-htaccess']);
            $this->assertTrue($updated['alter-html']['only-for-webps-that-exists']);

            $alreadyOff = [
                'enable-redirection-to-converter' => false,
                'enable-redirection-to-webp-realizer' => false,
                'alter-html' => ['only-for-webps-that-exists' => true],
            ];
            $this->assertSame($alreadyOff, ConversionErrorRecovery::disableDeliveryInConfig($alreadyOff));
        }

        public function testConfigFixDropsExpiredPause()
        {
            $config = Config::getDefaultConfig(true);
            foreach ($config['converters'] as &$converter) {
                if ($converter['converter'] == 'ewww') {
                    $converter['paused-until'] = time() - 10;
                }
            }
            unset($converter);
            $fixed = Config::fix($config, false);
            $ewww = $this->getEwwwConverter($fixed);
            $this->assertArrayNotHasKey('paused-until', $ewww);
        }

        // ---------------------------------------------------------------
        //  WordPress-side flag processing
        // ---------------------------------------------------------------

        private function setupWpStubs($converterOverrides = [])
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-conv-save-' . uniqid();
            $contentDir = $base . '/wp-content';
            mkdir($contentDir . '/webp-express/config', 0777, true);
            mkdir($contentDir . '/uploads', 0777, true);
            mkdir($contentDir . '/themes', 0777, true);
            mkdir($contentDir . '/plugins/webp-express', 0777, true);

            if (!defined('WP_CONTENT_DIR')) {
                define('WP_CONTENT_DIR', $contentDir);
            }
            if (!defined('ABSPATH')) {
                define('ABSPATH', $base . '/');
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', $contentDir . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN')) {
                define('WEBPEXPRESS_PLUGIN', $contentDir . '/plugins/webp-express/webp-express.php');
            }

            $GLOBALS['we_test_site_options'] = [
                'webp-express-config-hash' => '0123456789abcdef0123456789abcdef',
                'webp-express-runtime-config-foundation' => [
                    'capability-tests' => [
                        'passThroughHeaderWorking' => true,
                        'passThroughEnvWorking' => true,
                        'modRewriteWorking' => true,
                        'modHeaderWorking' => true,
                        'canRunTestScriptInWOD' => true,
                        'canRunTestScriptInWOD2' => true,
                    ],
                ],
            ];
            $GLOBALS['we_test_options'] = [];

            $config = Config::fix(Config::getDefaultConfig(true), false);
            foreach ($config['converters'] as &$converter) {
                if (isset($converterOverrides[$converter['converter']])) {
                    $converter = array_merge($converter, $converterOverrides[$converter['converter']]);
                }
            }
            unset($converter);
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;

            return [$base, $contentDir, $config];
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEwwwFailuresBelowThresholdDoNotPause()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs([
                'ewww' => [
                    'options' => [
                        'api-key' => 'primary',
                        'api-key-2' => 'backup',
                    ],
                ],
            ]);
            $weContentDir = $contentDir . '/webp-express';
            try {
                $now = time();
                $this->assertFalse($this->plantAndProcess(Flags::EWWW_FAILED, $weContentDir, ['now' => $now], 1));
                $this->assertFalse(Flags::exists(Flags::EWWW_FAILED, $weContentDir));
                $this->assertFalse($this->plantAndProcess(Flags::EWWW_FAILED, $weContentDir, ['now' => $now], 1));

                $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
                $ewww = $this->getEwwwConverter($stored);
                $this->assertArrayNotHasKey('paused-until', $ewww);
                $this->assertArrayNotHasKey('deactivated', $ewww);
                $this->assertFalse(Flags::isEwwwPaused($weContentDir, $now));
                $this->assertSame(
                    2,
                    $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION][Flags::EWWW_FAILED]['count']
                );
                $this->assertFalse(ConversionErrorRecovery::getEvent());
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testConsistentEwwwFailuresPauseConverterWithoutDeactivating()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs([
                'ewww' => [
                    'options' => [
                        'api-key' => 'primary',
                        'api-key-2' => 'backup',
                    ],
                ],
            ]);
            $weContentDir = $contentDir . '/webp-express';
            try {
                $now = time();
                $this->assertFalse($this->plantAndProcess(Flags::EWWW_FAILED, $weContentDir, ['now' => $now], 2));
                $this->assertTrue($this->plantAndProcess(Flags::EWWW_FAILED, $weContentDir, ['now' => $now], 1));

                $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
                $ewww = $this->getEwwwConverter($stored);
                $this->assertArrayNotHasKey('deactivated', $ewww);
                $this->assertSame('primary', $ewww['options']['api-key']);
                $this->assertSame('backup', $ewww['options']['api-key-2']);
                $this->assertSame($now + ConversionErrorRecovery::EWWW_PAUSE_SECONDS, $ewww['paused-until']);
                $this->assertArrayNotHasKey(
                    Flags::EWWW_FAILED,
                    isset($GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION])
                        ? $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION]
                        : []
                );

                $event = ConversionErrorRecovery::getEvent();
                $this->assertIsArray($event);
                $this->assertSame(['ewww'], $event['paused-converters']);
                $this->assertTrue($event['ewww-failed']);
                $this->assertArrayNotHasKey('deactivated-converters', $event);

                $state = json_decode($GLOBALS['we_test_options']['webp-express-state'], true);
                $this->assertContains(ConversionErrorRecovery::MESSAGE_ID, $state['dismissableGlobalMessageIds']);

                // The pause is signalled to standalone scripts via an
                // expiring reverse marker; no wod-options rewrite happens.
                $this->assertFileDoesNotExist(Paths::getWodOptionsFileName());
                $this->assertTrue(Flags::isEwwwPaused($weContentDir, $now));
                $this->assertFileExists(
                    $weContentDir . '/flags/to-standalone/ewww-paused-until-' . ($now + ConversionErrorRecovery::EWWW_PAUSE_SECONDS) . '.flag'
                );

                // If wod-options is generated later, paused-until is stripped
                // so the reverse flag is the sole standalone pause signal.
                $wodOptions = WodOptions::generate($stored);
                $wodEwww = null;
                foreach ($wodOptions['webp-convert']['convert']['converters'] as $converter) {
                    if ($converter['converter'] == 'ewww') {
                        $wodEwww = $converter;
                    }
                }
                $this->assertIsArray($wodEwww);
                $this->assertArrayNotHasKey('paused-until', $wodEwww);
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testStaleFailureCounterIsForgotten()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs([
                'ewww' => [
                    'options' => ['api-key' => 'primary'],
                ],
            ]);
            $weContentDir = $contentDir . '/webp-express';
            try {
                $now = time();
                $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION] = [
                    Flags::EWWW_FAILED => [
                        'count' => 2,
                        'since' => $now - ConversionErrorRecovery::FAILURE_WINDOW_SECONDS - 100,
                    ],
                ];

                $this->assertFalse($this->plantAndProcess(Flags::EWWW_FAILED, $weContentDir, ['now' => $now], 1));
                $ewww = $this->getEwwwConverter($GLOBALS['we_test_site_options']['webp-express-config']);
                $this->assertArrayNotHasKey('paused-until', $ewww);
                $this->assertSame(
                    1,
                    $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION][Flags::EWWW_FAILED]['count']
                );
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testBelowThresholdConversionFailureCountsWithoutProbing()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $weContentDir = $contentDir . '/webp-express';
            try {
                $probeCalled = false;
                $processed = $this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    [
                        'converter-status' => function () use (&$probeCalled) {
                            $probeCalled = true;
                            return ['gd' => 'broken'];
                        },
                    ],
                    1
                );
                $this->assertFalse($processed);
                $this->assertFalse($probeCalled);
                $this->assertFalse(Flags::exists(Flags::CONVERSION_FAILURE, $weContentDir));
                $this->assertSame(
                    1,
                    $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION][Flags::CONVERSION_FAILURE]['count']
                );
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testPerImageFailureWithWorkingProbeChangesNothing()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $weContentDir = $contentDir . '/webp-express';
            try {
                $processed = $this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    [
                        'converter-status' => function () {
                            // All converters pass the known-good test image:
                            // the failure was specific to one source image.
                            return [];
                        },
                    ],
                    ConversionErrorRecovery::CONVERTER_FAILED_THRESHOLD
                );
                $this->assertFalse($processed);
                $this->assertFalse(Flags::exists(Flags::CONVERSION_FAILURE, $weContentDir));
                $this->assertFalse(ConversionErrorRecovery::getEvent());
                $this->assertArrayNotHasKey(
                    Flags::CONVERSION_FAILURE,
                    isset($GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION])
                        ? $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION]
                        : []
                );
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFailingConvertersAreNotDeactivated()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $weContentDir = $contentDir . '/webp-express';
            try {
                $processed = $this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    [
                        'converter-status' => function () {
                            return ['gd' => 'broken'];
                        },
                    ],
                    ConversionErrorRecovery::CONVERTER_FAILED_THRESHOLD
                );
                $this->assertFalse($processed);
                $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
                $gd = $this->getConverterById($stored, 'gd');
                // Deactivation stays a manual choice; converters remain
                // available as fallbacks.
                $this->assertArrayNotHasKey('deactivated', $gd);
                $this->assertTrue($stored['enable-redirection-to-converter']);
                $this->assertTrue($stored['enable-redirection-to-webp-realizer']);
                $this->assertFalse(ConversionErrorRecovery::getEvent());
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testNoWorkingConverterStopsAlterHtmlReferencingMissingWebps()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            // Make gd the only active converter, with delivery already off
            // (so this exercises the alter-html part without generating
            // .htaccess files in the unit test).
            foreach ($config['converters'] as &$converter) {
                if ($converter['converter'] != 'gd') {
                    $converter['deactivated'] = true;
                }
            }
            unset($converter);
            $config['enable-redirection-to-converter'] = false;
            $config['enable-redirection-to-webp-realizer'] = false;
            $config['alter-html']['enabled'] = true;
            $config['alter-html']['only-for-webps-that-exists'] = false;
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;

            $weContentDir = $contentDir . '/webp-express';
            try {
                $processed = $this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    [
                        'converter-status' => function () {
                            return ['gd' => 'broken'];
                        },
                    ],
                    ConversionErrorRecovery::CONVERTER_FAILED_THRESHOLD
                );
                $this->assertTrue($processed);
                $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
                $this->assertTrue($stored['alter-html']['only-for-webps-that-exists']);
                $this->assertArrayNotHasKey('deactivated', $this->getConverterById($stored, 'gd'));

                $event = ConversionErrorRecovery::getEvent();
                $this->assertIsArray($event);
                $this->assertTrue($event['alter-html-option-changed']);
                $this->assertFalse($event['delivery-disabled']);
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testUnavailableProbeKeepsCounterForRetry()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $weContentDir = $contentDir . '/webp-express';
            try {
                $processed = $this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    [
                        'converter-status' => function () {
                            return null;
                        },
                    ],
                    ConversionErrorRecovery::CONVERTER_FAILED_THRESHOLD
                );
                $this->assertFalse($processed);
                $this->assertSame(
                    ConversionErrorRecovery::CONVERTER_FAILED_THRESHOLD,
                    $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION][Flags::CONVERSION_FAILURE]['count']
                );
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSingleConversionFailureWithOnlyPausedEwwwDoesNotDisableDelivery()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $now = time();
            foreach ($config['converters'] as &$converter) {
                if ($converter['converter'] == 'ewww') {
                    $converter['paused-until'] = $now + 3600;
                } else {
                    $converter['deactivated'] = true;
                }
            }
            unset($converter);
            $config['enable-redirection-to-converter'] = true;
            $config['enable-redirection-to-webp-realizer'] = true;
            $config['alter-html']['enabled'] = true;
            $config['alter-html']['only-for-webps-that-exists'] = false;
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;

            $weContentDir = $contentDir . '/webp-express';
            try {
                $this->assertFalse($this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    ['now' => $now],
                    1
                ));
                $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
                $this->assertTrue($stored['enable-redirection-to-converter']);
                $this->assertTrue($stored['enable-redirection-to-webp-realizer']);
                $this->assertFalse($stored['alter-html']['only-for-webps-that-exists']);
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testBelowThresholdFailureWithStaleNonWorkingConvertersDoesNotDisableDelivery()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            foreach ($config['converters'] as &$converter) {
                if ($converter['converter'] == 'gd') {
                    $converter['working'] = false;
                } else {
                    $converter['deactivated'] = true;
                }
            }
            unset($converter);
            $config['enable-redirection-to-converter'] = true;
            $config['enable-redirection-to-webp-realizer'] = true;
            $config['alter-html']['enabled'] = true;
            $config['alter-html']['only-for-webps-that-exists'] = false;
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;

            $weContentDir = $contentDir . '/webp-express';
            try {
                $this->assertFalse($this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    ['now' => time()],
                    1
                ));
                $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
                $this->assertTrue($stored['enable-redirection-to-converter']);
                $this->assertTrue($stored['enable-redirection-to-webp-realizer']);
                $this->assertFalse($stored['alter-html']['only-for-webps-that-exists']);
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testProbeCooldownPreventsFrequentProbes()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $weContentDir = $contentDir . '/webp-express';
            try {
                $now = 1000000;
                $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION] = [
                    Flags::CONVERSION_FAILURE => [
                        'count' => ConversionErrorRecovery::CONVERTER_FAILED_THRESHOLD - 1,
                        'since' => $now,
                    ],
                    ConversionErrorRecovery::LAST_PROBE_KEY => $now,
                ];
                $probeCalled = false;
                $processed = $this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    [
                        'now' => $now,
                        'converter-status' => function () use (&$probeCalled) {
                            $probeCalled = true;
                            return [];
                        },
                    ],
                    1
                );
                $this->assertFalse($processed);
                $this->assertFalse($probeCalled);

                // Once the cooldown has elapsed the probe runs again.
                $later = $now + ConversionErrorRecovery::PROBE_COOLDOWN_SECONDS + 1;
                $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION][ConversionErrorRecovery::LAST_PROBE_KEY] = $now;
                $processed = $this->plantAndProcess(
                    Flags::CONVERSION_FAILURE,
                    $weContentDir,
                    [
                        'now' => $later,
                        'converter-status' => function () use (&$probeCalled) {
                            $probeCalled = true;
                            return [];
                        },
                    ],
                    1
                );
                $this->assertFalse($processed);
                $this->assertTrue($probeCalled);
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFlagsAreNotConsumedWhenNoConfigIsStored()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            unset($GLOBALS['we_test_site_options']['webp-express-config']);
            $weContentDir = $contentDir . '/webp-express';
            try {
                Flags::plant(Flags::EWWW_FAILED, $weContentDir);
                Flags::plant(Flags::CONVERSION_FAILURE, $weContentDir);
                $this->assertFalse(ConversionErrorRecovery::processFlagsIfExists($weContentDir));
                $this->assertTrue(Flags::exists(Flags::EWWW_FAILED, $weContentDir));
                $this->assertTrue(Flags::exists(Flags::CONVERSION_FAILURE, $weContentDir));
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFlagsProcessIfAnyDispatchesConversionFlag()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $weContentDir = $contentDir . '/webp-express';
            try {
                $this->assertTrue(Flags::plant(Flags::CONVERSION_FAILURE, $weContentDir));
                Flags::processIfAny($weContentDir);
                $this->assertFalse(Flags::exists(Flags::CONVERSION_FAILURE, $weContentDir));
                $this->assertSame(
                    1,
                    $GLOBALS['we_test_site_options'][ConversionErrorRecovery::COUNTERS_OPTION][Flags::CONVERSION_FAILURE]['count']
                );
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFlagsProcessIfAnyDispatchesPlatformChangeFlag()
        {
            list($base, $contentDir, $config) = $this->setupWpStubs();
            $weContentDir = $contentDir . '/webp-express';
            try {
                // No stored config: EnvironmentCheck bails out after the flag
                // is cleared, which is all this dispatch test needs.
                unset($GLOBALS['we_test_site_options']['webp-express-config']);
                $this->assertTrue(Flags::plant(Flags::PLATFORM_CHANGE, $weContentDir));
                Flags::processIfAny($weContentDir);
                $this->assertFalse(Flags::exists(Flags::PLATFORM_CHANGE, $weContentDir));
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        public function testNoticeTemplateExistsForMessageId()
        {
            $this->assertFileExists(
                __DIR__ . '/../../lib/dismissable-global-messages/' . ConversionErrorRecovery::MESSAGE_ID . '.php'
            );
        }
    }
}
