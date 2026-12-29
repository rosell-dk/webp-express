<?php

namespace {
    /*
     * Minimal WordPress stubs for the config save funnel used by the
     * EwwwTools flag consumer (#686). Mirrors ConfigDatabaseStorageTest so
     * test file load order does not change their semantics.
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
            $GLOBALS['we_test_site_option_writes'] = isset($GLOBALS['we_test_site_option_writes']) ? $GLOBALS['we_test_site_option_writes'] + 1 : 1;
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
    use WebPExpress\EwwwTools;
    use WebPExpress\FileHelper;
    use WebPExpress\Paths;

    /**
     * #686: EwwwTools no longer edits outdated config filenames. A
     * non-functional api key is recorded by planting a flag in the
     * WebP Express content dir; the WordPress side consumes it and updates
     * the database-backed configuration.
     */
    class EwwwToolsTest extends TestCase
    {
        private function makeTempContentDir()
        {
            $dir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-ewww-' . uniqid();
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

        public function testMarkApiKeysAsNonFunctionalPlantsJsonFlag()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                $result = EwwwTools::markApiKeysAsNonFunctional(['bad-key', 'another-key'], $contentDir);

                $this->assertTrue($result);
                $flagFile = EwwwTools::getFlagFileName($contentDir);
                $this->assertFileExists($flagFile);
                // The flag must never contain the plaintext keys (#686 review)
                $flag = json_decode(file_get_contents($flagFile), true);
                $this->assertSame([hash('sha256', 'bad-key'), hash('sha256', 'another-key')], $flag);
                $this->assertStringNotContainsString('bad-key', file_get_contents($flagFile));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testMarkApiKeysAsNonFunctionalMergesWithExistingFlag()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                EwwwTools::markApiKeysAsNonFunctional(['bad-key'], $contentDir);
                EwwwTools::markApiKeysAsNonFunctional(['bad-key', 'second-key'], $contentDir);

                $flag = json_decode(file_get_contents(EwwwTools::getFlagFileName($contentDir)), true);
                $this->assertSame([hash('sha256', 'bad-key'), hash('sha256', 'second-key')], $flag);
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testMarkApiKeysAsNonFunctionalIgnoresEmptyInput()
        {
            $contentDir = $this->makeTempContentDir();
            try {
                $this->assertFalse(EwwwTools::markApiKeysAsNonFunctional([], $contentDir));
                $this->assertFalse(EwwwTools::markApiKeysAsNonFunctional(['', null, 123], $contentDir));
                $this->assertFileDoesNotExist(EwwwTools::getFlagFileName($contentDir));
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }

        public function testApplyingKeysSwitchesToUsableBackupKey()
        {
            $config = $this->ewwwConfig([
                'api-key' => 'bad-primary',
                'api-key-2' => 'good-backup',
            ]);
            $updated = EwwwTools::markApiKeysAsNonFunctionalInConfig($config, ['bad-primary']);
            $ewww = $this->getEwwwConverter($updated);

            $this->assertSame(['bad-primary'], $ewww['non-functional-api-keys']);
            $this->assertSame('good-backup', $ewww['options']['api-key']);
            $this->assertSame('bad-primary', $ewww['options']['api-key-2']);
            $this->assertArrayNotHasKey('deactivated', $ewww);
        }

        public function testApplyingKeysDeactivatesWhenNoBackupKeyExists()
        {
            $config = $this->ewwwConfig([
                'api-key' => 'bad-primary',
            ]);
            $updated = EwwwTools::markApiKeysAsNonFunctionalInConfig($config, ['bad-primary']);
            $ewww = $this->getEwwwConverter($updated);

            $this->assertSame(['bad-primary'], $ewww['non-functional-api-keys']);
            $this->assertTrue($ewww['deactivated']);
            $this->assertFalse($ewww['working']);
        }

        public function testApplyingKeysDeactivatesWhenBackupIsAlsoNonFunctional()
        {
            $config = $this->ewwwConfig(
                [
                    'api-key' => 'bad-primary',
                    'api-key-2' => 'bad-backup',
                ],
                ['non-functional-api-keys' => ['bad-backup']]
            );
            $updated = EwwwTools::markApiKeysAsNonFunctionalInConfig($config, ['bad-primary']);
            $ewww = $this->getEwwwConverter($updated);

            $this->assertSame(['bad-backup', 'bad-primary'], $ewww['non-functional-api-keys']);
            $this->assertSame('bad-primary', $ewww['options']['api-key']);
            $this->assertTrue($ewww['deactivated']);
            $this->assertFalse($ewww['working']);
        }

        public function testApplyingKeysDoesNotClobberANewlyConfiguredPrimaryKey()
        {
            // A stale flag for the old key must not rotate or deactivate a
            // key the admin has already replaced.
            $config = $this->ewwwConfig(
                [
                    'api-key' => 'new-good-key',
                    'api-key-2' => 'unused-backup',
                ],
                ['non-functional-api-keys' => ['old-bad-key']]
            );
            $updated = EwwwTools::markApiKeysAsNonFunctionalInConfig($config, ['old-bad-key']);

            $this->assertSame($config, $updated);
        }

        public function testApplyingKeysRecordsNewBadKeyWithoutTouchingReplacedPrimaryKey()
        {
            $config = $this->ewwwConfig([
                'api-key' => 'new-good-key',
                'api-key-2' => 'unused-backup',
            ]);
            $updated = EwwwTools::markApiKeysAsNonFunctionalInConfig($config, ['old-bad-key']);
            $ewww = $this->getEwwwConverter($updated);

            $this->assertSame(['old-bad-key'], $ewww['non-functional-api-keys']);
            $this->assertSame('new-good-key', $ewww['options']['api-key']);
            $this->assertSame('unused-backup', $ewww['options']['api-key-2']);
            $this->assertArrayNotHasKey('deactivated', $ewww);
        }

        public function testApplyingUnrelatedKeyDoesNotRotatePrimaryRecordedInEarlierRound()
        {
            // Finding 2 from the #686 review: rotation must be triggered by
            // the keys flagged in this round, not by the merged list.
            $config = $this->ewwwConfig(
                [
                    'api-key' => 'bad-primary',
                    'api-key-2' => 'good-backup',
                ],
                ['non-functional-api-keys' => ['bad-primary']]
            );
            $updated = EwwwTools::markApiKeysAsNonFunctionalInConfig($config, ['unrelated-key']);

            $ewww = $this->getEwwwConverter($updated);
            $this->assertSame('bad-primary', $ewww['options']['api-key']);
            $this->assertSame('good-backup', $ewww['options']['api-key-2']);
            $this->assertArrayNotHasKey('deactivated', $ewww);
        }

        public function testApplyingKeysWithoutEwwwConverterLeavesConfigUnchanged()
        {
            $config = ['converters' => [['converter' => 'gd', 'options' => []]]];
            $this->assertSame($config, EwwwTools::markApiKeysAsNonFunctionalInConfig($config, ['bad-key']));
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testProcessingFlagUpdatesDatabaseConfigAndWodOptions()
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-ewww-save-' . uniqid();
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
                'webp-express-environment-snapshot' => [
                    'htaccess-results' => [
                        'modRewriteWorking' => true,
                        'passThroughEnvWorking' => true,
                    ],
                ],
            ];
            $GLOBALS['we_test_options'] = [];

            $config = Config::fix(Config::getDefaultConfig(true), false);
            foreach ($config['converters'] as &$converter) {
                if ($converter['converter'] == 'ewww') {
                    $converter['options'] = [
                        'api-key' => 'bad-key',
                        'api-key-2' => 'good-key',
                    ];
                }
            }
            unset($converter);
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;

            try {
                $this->assertFalse(EwwwTools::processFlagIfExists($contentDir . '/webp-express'));

                $this->assertTrue(EwwwTools::markApiKeysAsNonFunctional(['bad-key'], $contentDir . '/webp-express'));
                $flagFile = EwwwTools::getFlagFileName($contentDir . '/webp-express');
                $this->assertFileExists($flagFile);

                $this->assertTrue(EwwwTools::processFlagIfExists($contentDir . '/webp-express'));
                $this->assertFileDoesNotExist($flagFile);

                $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
                $ewww = $this->getEwwwConverter($stored);
                $this->assertSame(['bad-key'], $ewww['non-functional-api-keys']);
                $this->assertSame('good-key', $ewww['options']['api-key']);
                $this->assertSame('bad-key', $ewww['options']['api-key-2']);

                $wodFile = Paths::getWodOptionsFileName();
                $this->assertFileExists($wodFile);
                $wodOptions = json_decode(file_get_contents($wodFile), true);
                $wodEwww = null;
                foreach ($wodOptions['webp-convert']['convert']['converters'] as $converter) {
                    if ($converter['converter'] == 'ewww') {
                        $wodEwww = $converter;
                    }
                }
                $this->assertIsArray($wodEwww);
                $this->assertSame('good-key', $wodEwww['options']['api-key']);
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testProcessingStaleFlagForReplacedKeyIsClearedWithoutChanges()
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-ewww-stale-' . uniqid();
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
                'webp-express-environment-snapshot' => [
                    'htaccess-results' => ['modRewriteWorking' => true, 'passThroughEnvWorking' => true],
                ],
            ];
            $GLOBALS['we_test_options'] = [];
            $config = Config::fix(Config::getDefaultConfig(true), false);
            foreach ($config['converters'] as &$converter) {
                if ($converter['converter'] == 'ewww') {
                    $converter['options'] = ['api-key' => 'new-good-key', 'api-key-2' => 'good-key'];
                }
            }
            unset($converter);
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;

            try {
                // Flag planted for the key that has since been replaced
                $this->assertTrue(EwwwTools::markApiKeysAsNonFunctional(['old-bad-key'], $contentDir . '/webp-express'));
                $this->assertFalse(EwwwTools::processFlagIfExists($contentDir . '/webp-express'));
                $this->assertFileDoesNotExist(EwwwTools::getFlagFileName($contentDir . '/webp-express'));
                $ewww = $this->getEwwwConverter($GLOBALS['we_test_site_options']['webp-express-config']);
                $this->assertSame('new-good-key', $ewww['options']['api-key']);
                $this->assertArrayNotHasKey('deactivated', $ewww);
            } finally {
                FileHelper::rrmdir($base);
            }
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testProcessingMalformedFlagClearsIt()
        {
            $contentDir = $this->makeTempContentDir();
            $flagFile = EwwwTools::getFlagFileName($contentDir);
            file_put_contents($flagFile, 'not json');

            try {
                $this->assertFalse(EwwwTools::processFlagIfExists($contentDir));
                $this->assertFileDoesNotExist($flagFile);
            } finally {
                FileHelper::rrmdir($contentDir);
            }
        }
    }
}
