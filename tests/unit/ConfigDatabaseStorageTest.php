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
}

namespace WebPExpressTests {

    use PHPUnit\Framework\TestCase;
    use WebPExpress\Config;
    use WebPExpress\HTAccessFoundation;
    use WebPExpress\Migrations\ConfigToDatabaseMigrator;
    use WebPExpress\Paths;

    require_once __DIR__ . '/../../lib/migrate/ConfigToDatabaseMigrator.php';

    class ConfigDatabaseStorageTest extends TestCase
    {
        private function setUpFixtures()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_site_option_writes'] = 0;
            $GLOBALS['we_test_fail_site_option_update'] = null;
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
            // #684: the snapshot is machine state and lives in its own
            // option now, values preserved verbatim (not re-stamped)
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $snapshot = $GLOBALS['we_test_site_options']['webp-express-environment-at-generation'];
            $this->assertSame('/var/www/site', $snapshot['document-root']);
            $this->assertArrayNotHasKey('wod-url-path', $snapshot);
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $snapshot);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation'];
            $this->assertSame('wod.php', $foundation['wod-url-path']);
            // The legacy file is left in place (downgrade fallback)
            $this->assertFileExists(Paths::getConfigFileName());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseFlattensLegacyPathsIntoFoundation()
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

            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $snapshot = $GLOBALS['we_test_site_options']['webp-express-environment-at-generation'];
            $this->assertSame('/var/www/site', $snapshot['document-root']);
            $this->assertArrayNotHasKey('wod-url-path', $snapshot);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation'];
            $this->assertSame('wod.php', $foundation['wod-url-path']);
            $this->assertSame(
                [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                $foundation['image-roots']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnsureConfigMigratedToDatabaseExtractsCapabilityTestsIntoSnapshot()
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
            $snapshot = $GLOBALS['we_test_site_options']['webp-express-environment-at-generation'];
            $this->assertSame('/var/www/site', $snapshot['document-root']);
            // #690: results live in the htaccess foundation, not in the snapshot
            $this->assertArrayNotHasKey('capability-tests', $snapshot);
            $this->assertSame($capabilityTests, $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']['capability-tests']);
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
                $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']['capability-tests']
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
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-htaccess-foundation';

            $this->assertFalse(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame($capabilityTests, $stored['base-htaccess-on-these-capability-tests']);
            $this->assertArrayNotHasKey('webp-express-htaccess-foundation', $GLOBALS['we_test_site_options']);

            $GLOBALS['we_test_fail_site_option_update'] = null;
            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);
            $this->assertSame(
                $capabilityTests,
                $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']['capability-tests']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testStoredHtaccessResultsPreferOwnOptionOverLegacyConfig()
        {
            $this->setUpFixtures();
            $legacy = ['modRewriteWorking' => true];
            $ownOptionResults = ['modRewriteWorking' => true, 'passThroughEnvWorking' => true];

            $this->assertSame($legacy, HTAccessFoundation::getCapabilityTests([
                'base-htaccess-on-these-capability-tests' => $legacy,
            ]));

            $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation'] = ['capability-tests' => $ownOptionResults];
            $this->assertSame($ownOptionResults, HTAccessFoundation::getCapabilityTests([
                'base-htaccess-on-these-capability-tests' => $legacy,
            ]));
            $this->assertSame($ownOptionResults, HTAccessFoundation::getCapabilityTests());

            unset($GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']);
            $this->assertFalse(HTAccessFoundation::getCapabilityTests(['operation-mode' => 'cdn-friendly']));
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveResultsStoresInOwnOptionAndUnchangedCountsAsSuccess()
        {
            $this->setUpFixtures();
            $results = ['modRewriteWorking' => true];

            $this->assertTrue(HTAccessFoundation::saveCapabilityTests($results));
            $this->assertSame(['capability-tests' => $results], $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']);

            // update_site_option() returns false for an unchanged value;
            // that must not count as failure
            $writesBefore = $GLOBALS['we_test_site_option_writes'];
            $this->assertTrue(HTAccessFoundation::saveCapabilityTests($results));
            $this->assertSame($writesBefore, $GLOBALS['we_test_site_option_writes']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigurationStoresCapabilityTestsInOwnOption()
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
            $snapshot = $GLOBALS['we_test_site_options']['webp-express-environment-at-generation'];
            $this->assertArrayNotHasKey('capability-tests', $snapshot);
            $this->assertSame($capabilityTests, $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']['capability-tests']);
            $this->assertArrayNotHasKey('wod-url-path', $snapshot);
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $snapshot);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigurationPreservesOrUpdatesStoredCapabilityTests()
        {
            $this->setUpFixtures();
            $this->defineSiteConstants();
            $initial = ['modRewriteWorking' => true];
            $updated = ['modRewriteWorking' => false];
            $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation'] = ['capability-tests' => $initial];
            $GLOBALS['we_test_site_options']['webp-express-config'] = ['operation-mode' => 'cdn-friendly'];
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);

            // An ordinary save preserves the stored results
            $this->assertTrue(Config::saveConfiguration($config));
            $this->assertSame(
                $initial,
                $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']['capability-tests']
            );

            // A save with freshly run tests stamps the new results
            $this->assertTrue(Config::saveConfiguration($config, $updated));
            $this->assertSame(
                $updated,
                $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']['capability-tests']
            );

            // Best effort (#690): a failed write of fresh results does not
            // fail the config save (the old results simply remain stored)
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-htaccess-foundation';
            $this->assertTrue(Config::saveConfiguration($config, ['modRewriteWorking' => 'new']));
            $this->assertSame(
                $updated,
                $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']['capability-tests']
            );
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testStoredPathsUsedInHtaccessUsesFlatSnapshotShape()
        {
            $this->setUpFixtures();
            $imageRoots = [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']];
            $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation'] = [
                'wod-url-path' => 'wod.php',
                'image-roots' => $imageRoots,
            ];

            $this->assertSame(
                ['wod-url-path' => 'wod.php', 'image-roots' => $imageRoots],
                Config::getStoredPathsUsedInHtaccess(['operation-mode' => 'cdn-friendly'])
            );

            // Legacy nested shape in the config group still works
            unset($GLOBALS['we_test_site_options']['webp-express-htaccess-foundation']);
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
        public function testWodOptionsAndNeededCheckReadCapabilityTestsFromOwnOption()
        {
            $this->setUpFixtures();
            $this->defineSiteConstants();
            $proven = [
                'modRewriteWorking' => true,
                'passThroughEnvWorking' => true,
            ];
            $GLOBALS['we_test_site_options']['webp-express-htaccess-foundation'] = ['capability-tests' => $proven];
            $config = Config::fix(['operation-mode' => 'cdn-friendly'], false, true);
            $config['enable-redirection-to-converter'] = false;
            $config['enable-redirection-to-webp-realizer'] = false;

            $wodOptions = Config::generateWodOptionsFromConfigObj($config);
            $this->assertSame($proven, $wodOptions['wod']['base-htaccess-on-these-capability-tests']);
            $this->assertFalse(Config::isWodOptionsFileNeeded($config, 'Apache/2.4'));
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
            $this->assertSame('old-wod', Config::loadWodOptions()['marker']);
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
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-environment-at-generation';

            $this->assertFalse(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            // Main config is preserved including its snapshot; nothing lost.
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame('/var/www/site', $stored['environment-when-config-was-saved']['document-root']);
            $this->assertArrayNotHasKey('webp-express-environment-at-generation', $GLOBALS['we_test_site_options']);

            // On the next run, extraction succeeds and strips it from the config.
            $GLOBALS['we_test_fail_site_option_update'] = null;
            $this->assertTrue(ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase());
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $this->assertSame(
                ['document-root' => '/var/www/site'],
                $GLOBALS['we_test_site_options']['webp-express-environment-at-generation']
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
        public function testSaveConfigurationFileRollsBackConfigWhenSnapshotSaveFails()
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
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-environment-at-generation';

            $this->assertFalse(Config::saveConfiguration($config));
            $this->assertSame($previous, $GLOBALS['we_test_site_options']['webp-express-config']);
            $this->assertArrayNotHasKey('webp-express-environment-at-generation', $GLOBALS['we_test_site_options']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSaveConfigurationFileRemovesFirstConfigWhenSnapshotSaveFails()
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
            $GLOBALS['we_test_fail_site_option_update'] = 'webp-express-environment-at-generation';

            $this->assertFalse(Config::saveConfiguration($config));
            $this->assertArrayNotHasKey('webp-express-config', $GLOBALS['we_test_site_options']);
        }
    }
}
