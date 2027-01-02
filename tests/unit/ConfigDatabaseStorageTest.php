<?php

namespace {
    /*
     * Minimal WordPress site-option stubs for the config storage layer
     * (#283). The main configuration is stored as the
     * "webp-express-config" site option; the stubs mirror the WordPress
     * semantics that matter here - in particular update_site_option()
     * returning false when the value did not change.
     *
     * This test needs its own WP_CONTENT_DIR fixture (for the legacy
     * file fallback), so each method runs in a separate process - the
     * same pattern as MultisiteUploadsRootTest.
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
                // WordPress: false when the value did not change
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
    if (!function_exists('wp_upload_dir')) {
        function wp_upload_dir($time = null, $create_dir = true)
        {
            return [
                'basedir' => WP_CONTENT_DIR . '/uploads',
                'baseurl' => 'http://example.com/wp-content/uploads',
            ];
        }
    }
    if (!function_exists('untrailingslashit')) {
        function untrailingslashit($string)
        {
            return rtrim($string, '/\\');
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
    if (!function_exists('get_home_path')) {
        function get_home_path()
        {
            return ABSPATH;
        }
    }
    if (!function_exists('wp_mkdir_p')) {
        function wp_mkdir_p($dir)
        {
            return is_dir($dir) || @mkdir($dir, 0777, true);
        }
    }
    if (!function_exists('add_filter')) {
        function add_filter($tag, $callback, $priority = 10, $args = 1)
        {
            return true;
        }
    }
    if (!function_exists('insert_with_markers')) {
        function insert_with_markers($filename, $marker, $lines)
        {
            if (isset($GLOBALS['we_test_insert_with_markers_result']) &&
                !$GLOBALS['we_test_insert_with_markers_result']) {
                return false;
            }
            $dir = dirname($filename);
            if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
                return false;
            }
            $content = "BEGIN {$marker}\n" . implode("\n", $lines) . "\nEND {$marker}\n";
            return (file_put_contents($filename, $content) !== false);
        }
    }
}

namespace WebPExpressTests {

    use PHPUnit\Framework\TestCase;
    use WebPExpress\Config;
    use WebPExpress\EnvironmentSnapshot;
    use WebPExpress\RuntimeConfigFoundation;
    use WebPExpress\RuntimeConfigGenerator;
    use WebPExpress\WodOptions;
    use WebPExpress\Migrations\ConfigToDatabaseMigrator;
    use WebPExpress\PathHelper;
    use WebPExpress\Paths;

    require_once __DIR__ . '/../../lib/migrate/ConfigToDatabaseMigrator.php';

    class ConfigDatabaseStorageTest extends TestCase
    {
        private function setUpFixtures()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_site_option_writes'] = 0;
            $GLOBALS['we_test_fail_site_option_update'] = null;
            $GLOBALS['we_test_insert_with_markers_result'] = true;
            $GLOBALS['we_test_options'] = [
                // deterministic legacy filename (Paths::getConfigHash reads this)
                'webp-express-config-hash' => '0123456789abcdef0123456789abcdef',
                'webp-express-config-migrated-cve-2025-11379' => true,
            ];

            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-configdb-' . uniqid();
            $content = $base . '/wp-content';
            mkdir($content . '/webp-express/config', 0777, true);

            if (!defined('WP_CONTENT_DIR')) {
                define('WP_CONTENT_DIR', $content);
            }
        }

        private function writeLegacyConfigFile($config)
        {
            file_put_contents(Paths::getConfigFileName(), json_encode($config));
        }

        private function defineSiteConstants()
        {
            if (!defined('ABSPATH')) {
                define('ABSPATH', dirname(WP_CONTENT_DIR) . '/');
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN')) {
                define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            }
            if (!defined('WEBPEXPRESS_PLUGIN_DIR')) {
                define('WEBPEXPRESS_PLUGIN_DIR', WP_PLUGIN_DIR . '/webp-express');
            }
        }

        private function prepareGenerationFixtures()
        {
            $this->setUpFixtures();
            $this->defineSiteConstants();
            $_SERVER['DOCUMENT_ROOT'] = str_replace('\\', '/', dirname(WP_CONTENT_DIR));
            foreach ([
                WP_CONTENT_DIR . '/uploads',
                WP_CONTENT_DIR . '/themes',
                WP_CONTENT_DIR . '/plugins/webp-express',
            ] as $dir) {
                @mkdir($dir, 0777, true);
            }
        }

        private function currentFoundation($capabilityTests)
        {
            return [
                'capability-tests' => $capabilityTests,
                'wod-url-path' => Paths::getWodUrlPath(),
                'image-roots' => Paths::getImageRootsDef(),
                'doc-root-available' => PathHelper::isDocRootAvailable(),
                'doc-root-resolvable' => PathHelper::isDocRootAvailableAndResolvable(),
                'doc-root-usable-for-structuring' => Paths::canUseDocRootForRelPaths(),
                'document-root' => $_SERVER['DOCUMENT_ROOT'],
            ];
        }

        private function completeCapabilityTests()
        {
            return [
                'passThroughHeaderWorking' => true,
                'passThroughEnvWorking' => true,
                'modRewriteWorking' => true,
                'modHeaderWorking' => true,
                'canRunTestScriptInWOD' => true,
                'canRunTestScriptInWOD2' => true,
            ];
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testLoadConfigPrefersDatabaseOverLegacyFile()
        {
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-config'] = ['marker' => 'database', 'operation-mode' => 'cdn-friendly'];
            $this->writeLegacyConfigFile(['marker' => 'file', 'operation-mode' => 'cdn-friendly']);

            $loaded = Config::loadConfig();
            $this->assertSame('database', $loaded['marker']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testLoadConfigFallsBackToLegacyFileWhenDatabaseIsEmpty()
        {
            // The transition window (#283): configs written by older
            // versions, before the migration has copied them, must still load.
            $this->setUpFixtures();
            $this->writeLegacyConfigFile(['marker' => 'file', 'operation-mode' => 'cdn-friendly']);

            $loaded = Config::loadConfig();
            $this->assertSame('file', $loaded['marker']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testLoadConfigReturnsFalseWhenNeitherStoreHasAConfig()
        {
            $this->setUpFixtures();

            $this->assertFalse(Config::loadConfig());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testLoadConfigFromDatabaseReturnsFalseWhenAbsentOrNotAnArray()
        {
            $this->setUpFixtures();

            $this->assertFalse(Config::loadConfigFromDatabase());

            $GLOBALS['we_test_site_options']['webp-express-config'] = 'not-an-array';
            $this->assertFalse(Config::loadConfigFromDatabase());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigToDatabaseStoresTheConfigArray()
        {
            $this->setUpFixtures();
            $config = ['operation-mode' => 'cdn-friendly', 'scope' => ['uploads'], 'nested' => ['a' => 1]];

            $this->assertTrue(Config::saveConfigToDatabase($config));
            $this->assertSame($config, $GLOBALS['we_test_site_options']['webp-express-config']);
            $this->assertSame($config, Config::loadConfigFromDatabase());

            $changed = $config;
            $changed['nested']['a'] = 2;
            $this->assertTrue(Config::saveConfigToDatabase($changed));
            $this->assertSame(2, $GLOBALS['we_test_site_options']['webp-express-config']['nested']['a']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigToDatabaseTreatsAnUnchangedValueAsSuccess()
        {
            // update_site_option() returns false when nothing changed -
            // that is success for a save, not a failure.
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-config'] = ['a' => 1];

            $this->assertTrue(Config::saveConfigToDatabase(['a' => 1]));
            $this->assertSame(0, $GLOBALS['we_test_site_option_writes']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testHasStoredConfigAcrossBothStores()
        {
            $this->setUpFixtures();
            $this->assertFalse(Config::hasStoredConfig());

            $this->writeLegacyConfigFile(['operation-mode' => 'cdn-friendly']);
            $this->assertTrue(Config::hasStoredConfig());

            // Database-only (the post-transition state: no legacy file)
            unlink(Paths::getConfigFileName());
            $GLOBALS['we_test_site_options']['webp-express-config'] = ['operation-mode' => 'cdn-friendly'];
            $this->assertTrue(Config::hasStoredConfig());
            // The legacy-named gate follows the same semantics
            $this->assertTrue(Config::isConfigFileThere());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseCopiesTheLegacyFileVerbatim()
        {
            // #683: the copy runs before the numbered migrations, with
            // the legacy snapshot placements normalized in memory.
            $this->setUpFixtures();
            $this->writeLegacyConfigFile([
                'operation-mode' => 'cdn-friendly',
                'document-root' => '/var/www/site',
                'paths-used-in-htaccess' => ['wod-url-path' => 'wod.php'],
            ]);

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame('cdn-friendly', $stored['operation-mode']);
            $this->assertArrayNotHasKey('document-root', $stored);
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $stored);
            // #694: machine state lives in the runtime-config foundation,
            // values preserved verbatim (not re-stamped)
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            $this->assertSame('/var/www/site', $foundation['document-root']);
            $this->assertSame('wod.php', $foundation['wod-url-path']);
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $foundation);
            // The legacy file is left in place (downgrade fallback)
            $this->assertFileExists(Paths::getConfigFileName());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseFlattensLegacyPathsIntoExistingFoundation()
        {
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-config'] = [
                'operation-mode' => 'cdn-friendly',
                'environment-when-config-was-saved' => [
                    'document-root' => '/var/www/site',
                    'paths-used-in-htaccess' => [
                        'wod-url-path' => 'wod.php',
                        'image-roots' => [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                    ],
                ],
            ];
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'capability-tests' => ['modRewriteWorking' => true],
            ];

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            $this->assertSame(['modRewriteWorking' => true], $foundation['capability-tests']);
            $this->assertSame('/var/www/site', $foundation['document-root']);
            $this->assertSame('wod.php', $foundation['wod-url-path']);
            $this->assertSame(
                [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                $foundation['image-roots']
            );
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $foundation);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseDoesNotOverwriteExistingFoundationKeys()
        {
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-config'] = [
                'operation-mode' => 'cdn-friendly',
                'environment-when-config-was-saved' => [
                    'document-root' => '/legacy/root',
                    'paths-used-in-htaccess' => [
                        'wod-url-path' => 'legacy-wod.php',
                        'image-roots' => [['id' => 'uploads', 'rel-path' => 'legacy-uploads']],
                    ],
                ],
            ];
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'document-root' => '/newer/root',
                'capability-tests' => ['modRewriteWorking' => true],
            ];

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            // Existing foundation values win over overlapping legacy keys.
            $this->assertSame('/newer/root', $foundation['document-root']);
            $this->assertSame(['modRewriteWorking' => true], $foundation['capability-tests']);
            // Missing fields are still filled from the legacy config.
            $this->assertSame('legacy-wod.php', $foundation['wod-url-path']);
            $this->assertSame(
                [['id' => 'uploads', 'rel-path' => 'legacy-uploads']],
                $foundation['image-roots']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabasePreservesUnrecognisedGroupKeys()
        {
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-config'] = [
                'operation-mode' => 'cdn-friendly',
                'environment-when-config-was-saved' => [
                    'document-root' => '/var/www/site',
                    'future-key' => 'keep-me',
                ],
            ];

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame(
                ['future-key' => 'keep-me'],
                $stored['environment-when-config-was-saved']
            );
            $this->assertSame(
                '/var/www/site',
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']['document-root']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseExtractsCapabilityTestsIntoFoundation()
        {
            $this->setUpFixtures();
            $capabilityTests = [
                'modRewriteWorking' => true,
                'passThroughEnvWorking' => true,
            ];
            $this->writeLegacyConfigFile([
                'operation-mode' => 'cdn-friendly',
                'environment-when-config-was-saved' => [
                    'document-root' => '/var/www/site',
                ],
                'base-htaccess-on-these-capability-tests' => $capabilityTests,
            ]);

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $this->assertArrayNotHasKey('webp-express-environment-snapshot', $GLOBALS['we_test_site_options']);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            $this->assertSame('/var/www/site', $foundation['document-root']);
            $this->assertSame($capabilityTests, $foundation['capability-tests']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseExtractsCapabilityTestsFromDatabaseConfig()
        {
            $this->setUpFixtures();
            $capabilityTests = ['modRewriteWorking' => false];
            $GLOBALS['we_test_site_options']['webp-express-config'] = [
                'operation-mode' => 'cdn-friendly',
                'base-htaccess-on-these-capability-tests' => $capabilityTests,
            ];

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);
            $this->assertSame(
                $capabilityTests,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']['capability-tests']
            );

            // Idempotent: a second run changes nothing
            $writesBefore = $GLOBALS['we_test_site_option_writes'];
            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $this->assertSame($writesBefore, $GLOBALS['we_test_site_option_writes']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testCapabilityTestsExtractionFailureKeepsThemInConfigAndCanRetry()
        {
            $this->setUpFixtures();
            $capabilityTests = ['modRewriteWorking' => true];
            $this->writeLegacyConfigFile([
                'operation-mode' => 'cdn-friendly',
                'base-htaccess-on-these-capability-tests' => $capabilityTests,
            ]);
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-runtime-config-foundation';

            $this->assertFalse(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame($capabilityTests, $stored['base-htaccess-on-these-capability-tests']);
            $this->assertArrayNotHasKey('webp-express-runtime-config-foundation', $GLOBALS['we_test_site_options']);

            $GLOBALS['we_test_fail_site_option_update'] = null;
            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);
            $this->assertSame(
                $capabilityTests,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']['capability-tests']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testStoredHtaccessResultsPreferFoundationAndFallbackToLegacyConfig()
        {
            $this->setUpFixtures();
            $legacy = ['modRewriteWorking' => true];
            $ownOptionResults = ['modRewriteWorking' => true, 'passThroughEnvWorking' => true];

            $this->assertSame($legacy, RuntimeConfigFoundation::getCapabilityTests([
                'base-htaccess-on-these-capability-tests' => $legacy,
            ]));

            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'capability-tests' => $ownOptionResults,
            ];
            $this->assertSame($ownOptionResults, RuntimeConfigFoundation::getCapabilityTests([
                'base-htaccess-on-these-capability-tests' => $legacy,
            ]));
            $this->assertSame($ownOptionResults, RuntimeConfigFoundation::getCapabilityTests());

            unset($GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']);
            $this->assertFalse(RuntimeConfigFoundation::getCapabilityTests(['operation-mode' => 'cdn-friendly']));
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigurationMovesLegacyCapabilityTestsWithoutStampingEnvironment()
        {
            $this->setUpFixtures();
            $this->defineSiteConstants();
            $capabilityTests = [
                'modRewriteWorking' => true,
                'passThroughEnvWorking' => true,
            ];
            $GLOBALS['we_test_site_options']['webp-express-config'] = ['operation-mode' => 'cdn-friendly'];
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $config['base-htaccess-on-these-capability-tests'] = $capabilityTests;

            $this->assertTrue(Config::saveConfiguration($config));

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);
            $this->assertArrayNotHasKey('webp-express-environment-snapshot', $GLOBALS['we_test_site_options']);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            $this->assertSame($capabilityTests, $foundation['capability-tests']);
            // A config-only save must not stamp the environment baseline (#694).
            $this->assertArrayNotHasKey('wod-url-path', $foundation);
            $this->assertArrayNotHasKey('document-root', $foundation);
            $this->assertArrayNotHasKey('doc-root-available', $foundation);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigurationDoesNotTouchExistingFoundation()
        {
            $this->setUpFixtures();
            $this->defineSiteConstants();
            $initialFoundation = [
                'doc-root-available' => true,
                'document-root' => '/old/root',
                'wod-url-path' => 'old-wod.php',
                'image-roots' => [['id' => 'uploads', 'rel-path' => 'old-uploads']],
                'capability-tests' => ['modRewriteWorking' => true],
            ];
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $initialFoundation;
            $GLOBALS['we_test_site_options']['webp-express-config'] = ['operation-mode' => 'cdn-friendly'];
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);

            // Even a failure to write the foundation must not affect a
            // config-only save: it does not touch the foundation at all.
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-runtime-config-foundation';
            $this->assertTrue(Config::saveConfiguration($config));
            $this->assertSame(
                $initialFoundation,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testStoredPathsUsedInHtaccessReadsFoundationAndLegacyConfig()
        {
            $this->setUpFixtures();
            $imageRoots = [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']];
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'wod-url-path' => 'wod.php',
                'image-roots' => $imageRoots,
            ];

            $this->assertSame(
                ['wod-url-path' => 'wod.php', 'image-roots' => $imageRoots],
                Config::getStoredPathsUsedInHtaccess(['operation-mode' => 'cdn-friendly'])
            );

            // Legacy nested shape in the config group still works
            unset($GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']);
            $this->assertSame(
                ['wod-url-path' => 'legacy-wod.php', 'image-roots' => $imageRoots],
                Config::getStoredPathsUsedInHtaccess([
                    'environment-when-config-was-saved' => [
                        'paths-used-in-htaccess' => [
                            'wod-url-path' => 'legacy-wod.php',
                            'image-roots' => $imageRoots,
                        ],
                    ],
                ])
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testWodOptionsAndNeededCheckReadCapabilityTestsFromFoundation()
        {
            $this->setUpFixtures();
            $this->defineSiteConstants();
            $proven = [
                'modRewriteWorking' => true,
                'passThroughEnvWorking' => true,
            ];
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'capability-tests' => $proven,
            ];
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $config['enable-redirection-to-converter'] = false;
            $config['enable-redirection-to-webp-realizer'] = false;

            $wodOptions = WodOptions::generate($config);
            $this->assertSame($proven, $wodOptions['wod']['base-htaccess-on-these-capability-tests']);
            $this->assertFalse(WodOptions::isNeeded($config, 'Apache/2.4'));

            // Explicit overrides are used before the foundation is stamped.
            $fresh = [
                'modRewriteWorking' => false,
                'passThroughEnvWorking' => false,
            ];
            $wodOptions = WodOptions::generate($config, $fresh);
            $this->assertSame($fresh, $wodOptions['wod']['base-htaccess-on-these-capability-tests']);
            $this->assertTrue(WodOptions::isNeeded($config, 'Apache/2.4', $fresh));
            $this->assertFalse(WodOptions::isNeeded($config, 'Apache/2.4', $proven));
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseIsANoOpWhenTheDatabaseAlreadyHasAConfig()
        {
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-config'] = ['marker' => 'database'];
            $this->writeLegacyConfigFile(['marker' => 'file']);

            $writesBefore = $GLOBALS['we_test_site_option_writes'];
            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $this->assertSame(['marker' => 'database'], $GLOBALS['we_test_site_options']['webp-express-config']);
            $this->assertSame($writesBefore, $GLOBALS['we_test_site_option_writes']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseReadsThePredictableLegacyFilename()
        {
            // #683: a pre-CVE-2025-11379 install only has config.json.
            // It is read directly - no rename to a randomized name first.
            $this->setUpFixtures();
            file_put_contents(Paths::getOldConfigFileName(), json_encode(['operation-mode' => 'cdn-friendly']));

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $this->assertSame('cdn-friendly', $GLOBALS['we_test_site_options']['webp-express-config']['operation-mode']);
            // Neither renamed away nor deleted: dormant downgrade fallback
            $this->assertFileExists(Paths::getOldConfigFileName());
            $this->assertFileDoesNotExist(Paths::getConfigFileName());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testMigrateWodOptionsFileIfNeededRenamesThePredictableLegacyFilename()
        {
            // #683: unlike the config file, wod-options stays live under
            // its randomized name, so the rename (and removal of the
            // predictable leftover) is kept.
            $this->setUpFixtures();
            file_put_contents(Paths::getOldWodOptionsFileName(), json_encode(['marker' => 'wod']));

            $this->assertTrue(ConfigToDatabaseMigrator::migrateWodOptionsFileIfNeeded());
            $this->assertFileDoesNotExist(Paths::getOldWodOptionsFileName());
            $this->assertFileExists(Paths::getWodOptionsFileName());
            $this->assertSame(['marker' => 'wod'], json_decode(file_get_contents(Paths::getWodOptionsFileName()), true));

            // Idempotent: a second run has nothing to do
            $this->assertTrue(ConfigToDatabaseMigrator::migrateWodOptionsFileIfNeeded());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testLoadConfigAndWodOptionsFallBackToPredictableLegacyFilenames()
        {
            // The pre-migration window: reads must find the predictable
            // names without mutating anything.
            $this->setUpFixtures();
            file_put_contents(Paths::getOldConfigFileName(), json_encode(['marker' => 'old-config']));
            file_put_contents(Paths::getOldWodOptionsFileName(), json_encode(['marker' => 'old-wod']));

            $this->assertSame('old-config', Config::loadConfig()['marker']);
            $this->assertSame('old-wod', WodOptions::load()['marker']);
            $this->assertFileExists(Paths::getOldConfigFileName());
            $this->assertFileExists(Paths::getOldWodOptionsFileName());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseWithoutAnyConfigReturnsFalse()
        {
            // E.g. a pre-configuration install, where migrate1 has yet
            // to create the config.
            $this->setUpFixtures();

            $this->assertFalse(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $this->assertFalse(isset($GLOBALS['we_test_site_options']['webp-express-config']));
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSnapshotExtractionFailureKeepsSnapshotInConfigAndCanRetry()
        {
            $this->setUpFixtures();
            $this->writeLegacyConfigFile([
                'operation-mode' => 'cdn-friendly',
                'environment-when-config-was-saved' => [
                    'document-root' => '/var/www/site',
                ],
            ]);
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-runtime-config-foundation';

            $this->assertFalse(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            // Main config is preserved including its snapshot; nothing lost.
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame('/var/www/site', $stored['environment-when-config-was-saved']['document-root']);
            $this->assertArrayNotHasKey('webp-express-runtime-config-foundation', $GLOBALS['we_test_site_options']);

            // On the next run, extraction succeeds and strips it from the config.
            $GLOBALS['we_test_fail_site_option_update'] = null;
            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $this->assertSame(
                ['document-root' => '/var/www/site'],
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFailedWodOptionsCleanupIsReportedAndWarns()
        {
            $this->setUpFixtures();
            // Make removal/rename impossible: the predictable path is a
            // directory and a randomized file already exists, so the
            // cleanup branch tries (and fails) to unlink the directory.
            mkdir(Paths::getOldWodOptionsFileName(), 0777, true);
            file_put_contents(Paths::getWodOptionsFileName(), '{}');
            $this->writeLegacyConfigFile(['operation-mode' => 'cdn-friendly']);

            $this->assertFalse(ConfigToDatabaseMigrator::migrateWodOptionsFileIfNeeded());

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $this->assertDirectoryExists(Paths::getOldWodOptionsFileName());
            $this->assertContains(
                '0.25.10/failed-renaming-config-file',
                \WebPExpress\State::getState('dismissableGlobalMessageIds', [])
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigurationDoesNotSaveConfigWhenLegacyMigrationFails()
        {
            $this->setUpFixtures();
            if (!defined('ABSPATH')) {
                define('ABSPATH', dirname(WP_CONTENT_DIR) . '/');
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN')) {
                define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            }

            $previous = ['operation-mode' => 'cdn-friendly', 'marker' => 'old'];
            $GLOBALS['we_test_site_options']['webp-express-config'] = $previous;
            $config = Config::fix(false, false, true);
            $config['marker'] = 'new';
            $config['base-htaccess-on-these-capability-tests'] = ['modRewriteWorking' => true];
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-runtime-config-foundation';

            $this->assertFalse(Config::saveConfiguration($config));
            $this->assertSame($previous, $GLOBALS['we_test_site_options']['webp-express-config']);
            $this->assertArrayNotHasKey('webp-express-runtime-config-foundation', $GLOBALS['we_test_site_options']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigurationLeavesNoConfigWhenLegacyMigrationFails()
        {
            $this->setUpFixtures();
            if (!defined('ABSPATH')) {
                define('ABSPATH', dirname(WP_CONTENT_DIR) . '/');
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN')) {
                define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            }

            $config = Config::fix(false, false, true);
            $config['base-htaccess-on-these-capability-tests'] = ['modRewriteWorking' => true];
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-runtime-config-foundation';

            $this->assertFalse(Config::saveConfiguration($config));
            $this->assertArrayNotHasKey('webp-express-config', $GLOBALS['we_test_site_options']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFullGenerationStampsCompleteFoundation()
        {
            $this->prepareGenerationFixtures();
            $capabilityTests = $this->completeCapabilityTests();
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $seeded = $this->currentFoundation($capabilityTests);
            $seeded['document-root'] = '/old/root';
            $seeded['doc-root-available'] = false;
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $seeded;

            $result = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config);

            $this->assertTrue($result->configSaved);
            $this->assertTrue($result->wodOptionsSaved);
            $this->assertTrue($result->rulesSaved);
            $this->assertTrue($result->rulesResult[0]);
            $this->assertTrue($result->foundationStamped);
            $this->assertTrue($result->isFullSuccess());
            $this->assertNull($result->failedStage());
            $this->assertArrayNotHasKey('webp-express-environment-snapshot', $GLOBALS['we_test_site_options']);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            foreach ([
                'capability-tests',
                'wod-url-path',
                'image-roots',
                'doc-root-available',
                'doc-root-resolvable',
                'doc-root-usable-for-structuring',
                'document-root',
            ] as $key) {
                $this->assertArrayHasKey($key, $foundation);
            }
            $this->assertSame($capabilityTests, $foundation['capability-tests']);
            $this->assertSame(Paths::getWodUrlPath(), $foundation['wod-url-path']);
            $this->assertSame(Paths::getImageRootsDef(), $foundation['image-roots']);
            // New schema (#696): abs-path always, rel-path when computable.
            foreach ($foundation['image-roots'] as $rootDef) {
                $this->assertArrayHasKey('abs-path', $rootDef);
                $this->assertArrayHasKey('rel-path', $rootDef);
            }
            $this->assertSame($_SERVER['DOCUMENT_ROOT'], $foundation['document-root']);
            $this->assertNotSame('/old/root', $foundation['document-root']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testStampReplacesStaleBuildInputsAndBaseline()
        {
            $this->prepareGenerationFixtures();
            $capabilityTests = $this->completeCapabilityTests();
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'capability-tests' => ['modRewriteWorking' => false],
                'wod-url-path' => 'old-wod.php',
                'image-roots' => [['id' => 'uploads', 'rel-path' => 'old-uploads']],
                'doc-root-available' => false,
                'document-root' => '/old/root',
            ];

            $this->assertTrue(RuntimeConfigFoundation::stamp($capabilityTests));

            $expected = $this->currentFoundation($capabilityTests);
            $this->assertEquals($expected, $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFailedRuleWriteDoesNotAdvanceFoundation()
        {
            $this->prepareGenerationFixtures();
            $capabilityTests = $this->completeCapabilityTests();
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $staleFoundation = $this->currentFoundation($capabilityTests);
            $staleFoundation['document-root'] = '/old/root';
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $staleFoundation;
            $GLOBALS['we_test_insert_with_markers_result'] = false;

            $result = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config);

            $this->assertTrue($result->configSaved);
            $this->assertTrue($result->wodOptionsSaved);
            $this->assertFalse($result->rulesSaved);
            $this->assertFalse($result->rulesResult[0]);
            $this->assertFalse($result->foundationStamped);
            $this->assertFalse($result->isFullSuccess());
            $this->assertSame('rules', $result->failedStage());
            $this->assertSame(
                $staleFoundation,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFoundationStampFailureIsReportedSeparatelyFromFileWrites()
        {
            $this->prepareGenerationFixtures();
            $capabilityTests = $this->completeCapabilityTests();
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $staleFoundation = $this->currentFoundation($capabilityTests);
            $staleFoundation['document-root'] = '/old/root';
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $staleFoundation;
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-runtime-config-foundation';

            $result = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config);

            // File/config writes succeeded; the stamp failure is reported
            // separately instead of being conflated with them.
            $this->assertTrue($result->configSaved);
            $this->assertTrue($result->wodOptionsSaved);
            $this->assertTrue($result->rulesSaved);
            $this->assertTrue($result->rulesResult[0]);
            $this->assertFalse($result->foundationStamped);
            $this->assertFalse($result->isFullSuccess());
            $this->assertSame('foundation', $result->failedStage());
            $this->assertSame(
                $staleFoundation,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFailedWodOptionsWriteDoesNotAdvanceFoundation()
        {
            $this->prepareGenerationFixtures();
            $capabilityTests = $this->completeCapabilityTests();
            $config = Config::fix(['operation-mode' => 'varied-image-responses'], false, true);
            $config['enable-redirection-to-converter'] = true;
            $staleFoundation = $this->currentFoundation($capabilityTests);
            $staleFoundation['document-root'] = '/old/root';
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $staleFoundation;

            // Make the config directory uncreatable: replace it with a file.
            $configDir = Paths::getConfigDirAbs();
            \WebPExpress\FileHelper::rrmdir($configDir);
            file_put_contents($configDir, 'blocker');

            $result = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config);

            $this->assertTrue($result->configSaved);
            $this->assertFalse($result->wodOptionsSaved);
            $this->assertFalse($result->rulesSaved);
            $this->assertNull($result->rulesResult);
            $this->assertFalse($result->foundationStamped);
            $this->assertFalse($result->isFullSuccess());
            $this->assertSame('wod-options', $result->failedStage());
            $this->assertSame(
                $staleFoundation,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }

        /**
         * The database config write is the first generation stage: when it
         * fails, nothing else is attempted and the result says so explicitly
         * (#698).
         *
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFailedConfigWriteStopsGenerationAndReportsConfigStage()
        {
            $this->prepareGenerationFixtures();
            $capabilityTests = $this->completeCapabilityTests();
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            // Same rule-relevant settings, different stored payload, so the
            // config write is attempted but rules do not need re-probing.
            $previous = $config;
            $previous['marker'] = 'old';
            $GLOBALS['we_test_site_options']['webp-express-config'] = $previous;
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] =
                $this->currentFoundation($capabilityTests);
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-config';

            $result = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config);

            $this->assertFalse($result->configSaved);
            $this->assertFalse($result->wodOptionsSaved);
            $this->assertFalse($result->rulesSaved);
            $this->assertNull($result->rulesResult);
            $this->assertFalse($result->foundationStamped);
            $this->assertFalse($result->isFullSuccess());
            $this->assertSame('config', $result->failedStage());
            $this->assertSame($previous, $GLOBALS['we_test_site_options']['webp-express-config']);
        }

        /**
         * Rules are written on both branches of rewriteRulesNeededUpdate;
         * the flag only reflects whether capability probes were triggered
         * (#698).
         *
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testRulesAreWrittenWhetherOrNotUpdateWasNeeded()
        {
            $this->prepareGenerationFixtures();
            // HTAccessCapabilityTestRunner includes the plugin's runtime
            // autoload relative to the fixture plugin dir; the cached probe
            // results below avoid needing the real vendor tree.
            $pluginVendor = WP_PLUGIN_DIR . '/webp-express/vendor';
            @mkdir($pluginVendor, 0777, true);
            file_put_contents($pluginVendor . '/autoload.php', "<?php\n");
            $capabilityTests = $this->completeCapabilityTests();
            \WebPExpress\HTAccessCapabilityTestRunner::$cachedResults = $capabilityTests;
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] =
                $this->currentFoundation($capabilityTests);

            $unchanged = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config);
            $forced = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config, true);

            $this->assertFalse($unchanged->rewriteRulesNeededUpdate);
            $this->assertTrue($unchanged->rulesSaved);
            $this->assertTrue($unchanged->isFullSuccess());
            $this->assertTrue($forced->rewriteRulesNeededUpdate);
            $this->assertTrue($forced->rulesSaved);
            $this->assertTrue($forced->isFullSuccess());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testWodOnlySaveDoesNotAdvanceFoundation()
        {
            $this->prepareGenerationFixtures();
            $capabilityTests = $this->completeCapabilityTests();
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $staleFoundation = $this->currentFoundation($capabilityTests);
            $staleFoundation['document-root'] = '/old/root';
            $staleFoundation['wod-url-path'] = 'old-wod.php';
            $GLOBALS['we_test_site_options']['webp-express-config'] = $config;
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $staleFoundation;

            $this->assertTrue(RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded($config));
            $this->assertSame(
                $staleFoundation,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testWodOnlySaveWithoutCompleteCapabilityResultsFailsWithoutWriting()
        {
            $this->prepareGenerationFixtures();
            $config = Config::fix(['operation-mode' => 'varied-image-responses'], false, true);
            $config['enable-redirection-to-converter'] = true;

            // Absent, empty and partial capability sets must all be refused.
            $cases = [
                null,
                ['capability-tests' => []],
                ['capability-tests' => ['modRewriteWorking' => true]],
            ];
            foreach ($cases as $i => $foundation) {
                unset($GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']);
                if ($foundation !== null) {
                    $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $foundation;
                }
                $this->assertFalse(
                    RuntimeConfigGenerator::saveConfigurationAndWodOptionsFailIfNoCapabilityTests($config),
                    'case ' . $i
                );
                $this->assertFileDoesNotExist(Paths::getWodOptionsFileName(), 'case ' . $i);
            }

            // No foundation/capability results were fabricated.
            unset($GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']);
            $this->assertArrayNotHasKey(
                'webp-express-runtime-config-foundation',
                $GLOBALS['we_test_site_options']
            );
        }

        public function testCompleteCapabilityTestsHelperValidatesAllKeys()
        {
            $complete = $this->completeCapabilityTests();
            $this->assertTrue(RuntimeConfigFoundation::isCompleteCapabilityTests($complete));
            $this->assertTrue(RuntimeConfigFoundation::isCompleteCapabilityTests([
                'passThroughHeaderWorking' => null,
                'passThroughEnvWorking' => null,
                'modRewriteWorking' => null,
                'modHeaderWorking' => null,
                'canRunTestScriptInWOD' => null,
                'canRunTestScriptInWOD2' => null,
            ]));
            $this->assertFalse(RuntimeConfigFoundation::isCompleteCapabilityTests([]));
            foreach (array_keys($complete) as $key) {
                $partial = $complete;
                unset($partial[$key]);
                $this->assertFalse(
                    RuntimeConfigFoundation::isCompleteCapabilityTests($partial),
                    'missing ' . $key
                );
            }
            $this->assertFalse(RuntimeConfigFoundation::isCompleteCapabilityTests(false));
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testStoredFoundationPrefersOptionAndFillsMissingKeysFromLegacyConfig()
        {
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'document-root' => '/from/option',
                'capability-tests' => ['modRewriteWorking' => true],
            ];
            $config = [
                'environment-when-config-was-saved' => [
                    'document-root' => '/from/legacy',
                    'doc-root-available' => true,
                    'image-roots' => [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                    'paths-used-in-htaccess' => [
                        'wod-url-path' => 'legacy-wod.php',
                    ],
                ],
                'base-htaccess-on-these-capability-tests' => ['modRewriteWorking' => false],
            ];

            $foundation = RuntimeConfigFoundation::getStoredFoundation($config);

            $this->assertSame('/from/option', $foundation['document-root']);
            $this->assertSame(['modRewriteWorking' => true], $foundation['capability-tests']);
            $this->assertTrue($foundation['doc-root-available']);
            $this->assertSame('legacy-wod.php', $foundation['wod-url-path']);
            $this->assertSame(
                [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                $foundation['image-roots']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testWodOnlySaveRunCapabilityTestsVariantRoutesToFullGenerationWhenMissing()
        {
            $source = file_get_contents(dirname(dirname(__DIR__)) . '/lib/classes/RuntimeConfigGenerator.php');
            $start = strpos($source, 'function saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded');
            $this->assertNotFalse($start);
            $end = strpos($source, 'function regenerateConfigAndHtaccessFiles', $start);
            $this->assertNotFalse($end);
            $method = substr($source, $start, $end - $start);
            $this->assertStringContainsString('saveConfigurationAndHTAccess($config)', $method);
            $this->assertStringContainsString('$result->isFullSuccess()', $method);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testPluginReactivationRoutesThroughFullGenerationFunnel()
        {
            $source = file_get_contents(dirname(dirname(__DIR__)) . '/lib/classes/PluginActivate.php');
            $this->assertStringContainsString(
                'RuntimeConfigGenerator::saveConfigurationAndHTAccess($config)',
                $source
            );
            $this->assertStringContainsString(
                '$saveResult->isFullSuccess()',
                $source
            );
            $this->assertStringNotContainsString('HTAccess::saveRules(', $source);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnvironmentSnapshotReadsStoredSnapshotFromFoundationOption()
        {
            $this->setUpFixtures();
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'doc-root-available' => true,
                'document-root' => '/var/www/site',
                'image-roots' => [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                'capability-tests' => ['modRewriteWorking' => true],
            ];

            $stored = EnvironmentSnapshot::getStoredSnapshot();

            $this->assertTrue($stored['doc-root-available']);
            $this->assertSame('/var/www/site', $stored['document-root']);
            $this->assertSame(
                [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                $stored['image-roots']
            );

            // A foundation carrying only capability results is not a baseline.
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = [
                'capability-tests' => ['modRewriteWorking' => true],
            ];
            $this->assertFalse(EnvironmentSnapshot::getStoredSnapshot());
        }
    }
}
