<?php

namespace {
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
    if (!function_exists('wp_upload_dir')) {
        function wp_upload_dir($time = null, $create_dir = true)
        {
            $blogId = isset($GLOBALS['we_test_blog_id']) ? $GLOBALS['we_test_blog_id'] : 1;
            $contentDir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : sys_get_temp_dir();
            $basedir = $contentDir . '/uploads';
            $baseurl = 'http://example.com/wp-content/uploads';
            if ($blogId != 1) {
                $basedir .= '/sites/' . $blogId;
                $baseurl .= '/sites/' . $blogId;
            }
            return [
                'basedir' => $basedir,
                'baseurl' => $baseurl,
            ];
        }
    }
    if (!function_exists('get_home_path')) {
        function get_home_path()
        {
            return defined('ABSPATH') ? ABSPATH : sys_get_temp_dir();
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
    if (!function_exists('wp_schedule_single_event')) {
        function wp_schedule_single_event($timestamp, $hook)
        {
            $GLOBALS['we_test_scheduled_events'][] = $hook;
            return true;
        }
    }
    if (!function_exists('imagewebp')) {
        function imagewebp()
        {
            return false;
        }
    }
    if (!defined('IMG_WEBP_LOSSLESS')) {
        define('IMG_WEBP_LOSSLESS', 1);
    }
}

namespace WebPExpressTests {

    use PHPUnit\Framework\TestCase;
    use WebPExpress\MigrationRegenerator;
    use WebPExpress\Migrations\MigrationContext;
    use WebPExpress\Migrations\MigrationFinalizer;
    use WebPExpress\Migrations\MigrationStep;

    /**
     * #683 pipeline: steps are autoloaded classes implementing
     * MigrationStep, the runner loads/saves the config once per step
     * through the context, and the persist leaves the environment
     * snapshot untouched.
     *
     * @runTestsInSeparateProcesses
     * @preserveGlobalState disabled
     */
    class MigrationPipelineTest extends TestCase
    {
        public function testAllStepClassesExistAndImplementTheInterface()
        {
            for ($n = 1; $n <= 20; $n++) {
                $class = '\WebPExpress\Migrations\Steps\Migrate' . $n;
                $this->assertTrue(class_exists($class), $class . ' should be autoloadable');
                $this->assertInstanceOf(MigrationStep::class, new $class());
            }
        }

        public function testSteps15And16SkipTo17()
        {
            $this->assertSame(17, (new \WebPExpress\Migrations\Steps\Migrate15())->skipTo);
            $this->assertSame(17, (new \WebPExpress\Migrations\Steps\Migrate16())->skipTo);
        }

        public function testContextSaveStripsTheEnvironmentSnapshotFromTheConfig()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];

            $ctx = new MigrationContext([
                'operation-mode' => 'cdn-friendly',
                'environment-when-config-was-saved' => ['document-root' => '/var/www'],
                'document-root' => '/legacy',
                'paths-used-in-htaccess' => ['wod-url-path' => 'wod.php'],
            ]);

            $this->assertTrue($ctx->saveConfig());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame('cdn-friendly', $stored['operation-mode']);
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $this->assertArrayNotHasKey('document-root', $stored);
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $stored);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            $this->assertSame('/var/www', $foundation['document-root']);
            $this->assertSame('wod.php', $foundation['wod-url-path']);
        }

        public function testContextSaveExtractsCapabilityTestsToTheFoundation()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];
            $capabilityTests = ['modRewriteWorking' => true];

            $ctx = new MigrationContext([
                'operation-mode' => 'cdn-friendly',
                'base-htaccess-on-these-capability-tests' => $capabilityTests,
            ]);

            $this->assertTrue($ctx->saveConfig());

            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame('cdn-friendly', $stored['operation-mode']);
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);
            $this->assertSame(
                $capabilityTests,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']['capability-tests']
            );
        }

        public function testFlushMessagesDeliversAllQueuedMessages()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];
            \WebPExpress\State::setState('pendingMessages', []);
            \WebPExpress\State::setState('dismissableMessageIds', []);
            \WebPExpress\State::setState('dismissableGlobalMessageIds', []);

            $ctx = new MigrationContext([]);
            $ctx->addMessage('info', 'info');
            $ctx->addMessage('success', 'success');
            $ctx->addMessage('warning', 'warning');
            $ctx->addMessage('error', 'error');
            $ctx->addDismissableMessage('general/test-dismissable');
            $ctx->addGlobalDismissableMessage('general/test-global');
            $ctx->flushMessages();

            $pending = \WebPExpress\State::getState('pendingMessages', []);
            $this->assertCount(4, $pending);
            $this->assertSame(['info', 'success', 'warning', 'error'], array_column($pending, 'level'));
            $this->assertSame(['general/test-dismissable'], \WebPExpress\State::getState('dismissableMessageIds', []));
            $this->assertSame(['general/test-global'], \WebPExpress\State::getState('dismissableGlobalMessageIds', []));
        }

        public function testGlobalNoticeFromAnEarlierStepSurvivesLaterFlushes()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];
            \WebPExpress\State::setState('pendingMessages', []);
            \WebPExpress\State::setState('dismissableMessageIds', []);
            \WebPExpress\State::setState('dismissableGlobalMessageIds', []);

            $ctx = new MigrationContext([]);
            // Queued by Migrate18 (0.26.0); flushed before later steps run.
            $ctx->addGlobalDismissableMessage('0.26.0/gd-lossless');
            $ctx->flushMessages();

            $ctx->addMessage('info', 'later step');
            $ctx->flushMessages();

            $this->assertSame(
                ['0.26.0/gd-lossless'],
                \WebPExpress\State::getState('dismissableGlobalMessageIds', [])
            );
        }

        public function testContextRegenerationFlags()
        {
            $ctx = new MigrationContext([]);
            $this->assertFalse($ctx->needsHtaccessRegeneration);
            $this->assertFalse($ctx->needsWodOptionsRegeneration);
            $ctx->requestHtaccessRegeneration();
            $ctx->requestWodOptionsRegeneration();
            $this->assertTrue($ctx->needsHtaccessRegeneration);
            $this->assertTrue($ctx->needsWodOptionsRegeneration);
        }

        public function testRawLegacyConfigGetsDefaultsWhenFixedAfterMigrate4()
        {
            // Migrate1 on a 0.x install produces this raw shape.
            $ctx = new MigrationContext([
                'image-types' => 3,
                'max-quality' => 80,
                'fail' => 'original',
                'converters' => [],
                'forward-query-string' => true,
            ]);

            // Migrate4 runs against the raw config, then the runner fixes it.
            (new \WebPExpress\Migrations\Steps\Migrate4())->up($ctx);
            $ctx->fixConfig();

            $this->assertSame('varied-image-responses', $ctx->config['operation-mode']);
            $this->assertSame('separate', $ctx->config['destination-folder']);
            $this->assertTrue($ctx->config['enable-redirection-to-converter']);
            $this->assertTrue($ctx->config['enable-redirection-to-webp-realizer']);
            $this->assertArrayHasKey('cache-control-custom', $ctx->config);
            $this->assertArrayHasKey('web-service', $ctx->config);
            $this->assertArrayHasKey('scope', $ctx->config);
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $ctx->config);
        }

        public function testFixAfterMigrate4PreservesLegacyTweakedMode()
        {
            $ctx = new MigrationContext([
                'image-types' => 3,
                'max-quality' => 80,
                'fail' => 'report-as-image',
                'converters' => [],
                'forward-query-string' => true,
            ]);

            (new \WebPExpress\Migrations\Steps\Migrate4())->up($ctx);
            $this->assertSame('tweaked', $ctx->config['operation-mode']);

            $ctx->fixConfig();

            // A pre-Migrate4 fix would have reset fail to "original" here.
            $this->assertSame('report-as-image', $ctx->config['fail']);
            $this->assertSame('tweaked', $ctx->config['operation-mode']);
        }

        public function testFixConfigAppliesChangedOperationMode()
        {
            $ctx = new MigrationContext([
                'operation-mode' => 'varied-responses',
                'converters' => [],
            ]);
            $ctx->fixConfig();
            $this->assertSame('varied-image-responses', $ctx->config['operation-mode']);

            $ctx->config['operation-mode'] = 'no-conversion';
            $ctx->fixConfig();
            $this->assertSame('no-conversion', $ctx->config['operation-mode']);
            $this->assertFalse($ctx->config['enable-redirection-to-converter']);
            $this->assertFalse($ctx->config['enable-redirection-to-webp-realizer']);
            $this->assertSame('mingled', $ctx->config['destination-folder']);
            $this->assertTrue($ctx->config['alter-html']['only-for-webps-that-exists']);
            $this->assertFalse($ctx->config['web-service']['enabled']);
            $this->assertSame(['uploads'], $ctx->config['scope']);
        }

        public function testFinalizerRequestsPendingRegenerationWhenWodWriteFails()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];

            $ctx = new MigrationContext([
                'base-htaccess-on-these-capability-tests' => [],
            ]);
            $ctx->requestWodOptionsRegeneration();

            $writes = 0;
            $complete = MigrationFinalizer::finalize($ctx, function ($config) use (&$writes) {
                $writes++;
                return false;
            });

            $this->assertFalse($complete);
            $this->assertSame(1, $writes);
            $this->assertTrue($ctx->needsWodOptionsRegeneration);
            $this->assertNotFalse(MigrationRegenerator::getPendingRegeneration());
        }

        public function testFinalizerDoesNotRequestPendingRegenerationWhenWodWriteSucceeds()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];

            $ctx = new MigrationContext([
                'base-htaccess-on-these-capability-tests' => [],
            ]);
            $ctx->requestWodOptionsRegeneration();

            $complete = MigrationFinalizer::finalize($ctx, function ($config) {
                return true;
            });

            $this->assertTrue($complete);
            $this->assertFalse(MigrationRegenerator::getPendingRegeneration());
        }

        public function testFinalizerFindsCapabilityTestsInTheFoundation()
        {
            $foundation = [
                'capability-tests' => ['modRewriteWorking' => true],
            ];
            $GLOBALS['we_test_site_options'] = [
                'webp-express-runtime-config-foundation' => $foundation,
            ];
            $GLOBALS['we_test_options'] = [];

            $ctx = new MigrationContext(['operation-mode' => 'cdn-friendly']);
            $ctx->requestWodOptionsRegeneration();
            $writes = 0;

            $complete = MigrationFinalizer::finalize($ctx, function ($config) use (&$writes) {
                $writes++;
                return true;
            });

            $this->assertTrue($complete);
            $this->assertSame(1, $writes);
            $this->assertFalse(MigrationRegenerator::getPendingRegeneration());
            // The early wod-options write does not touch the foundation.
            $this->assertSame(
                $foundation,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }

        public function testFinalizerStillDefersWhenHtaccessNeedsRegeneration()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];

            $ctx = new MigrationContext([
                'base-htaccess-on-these-capability-tests' => [],
            ]);
            $ctx->requestWodOptionsRegeneration();
            $ctx->requestHtaccessRegeneration();

            $complete = MigrationFinalizer::finalize($ctx, function ($config) {
                return true;
            });

            $this->assertFalse($complete);
            $this->assertTrue($ctx->needsWodOptionsRegeneration);
            $this->assertNotFalse(MigrationRegenerator::getPendingRegeneration());
        }

        public function testPostPersistActionsAreQueuedUntilRunAndRunOnce()
        {
            $ctx = new MigrationContext([]);
            $runs = 0;
            $ctx->afterPersist(function () use (&$runs) {
                $runs++;
            });

            $this->assertSame(0, $runs);
            $ctx->runPostPersistActions();
            $this->assertSame(1, $runs);
            $ctx->runPostPersistActions();
            $this->assertSame(1, $runs);
        }

        public function testMigrate1DefersLegacyCleanupUntilAfterPersist()
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-migrate1-' . uniqid();
            define('WP_CONTENT_DIR', $base . '/wp-content');
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [
                'webp_express_converters' => json_encode([['converter' => 'cwebp', 'id' => 'cwebp']]),
                'webp_express_failure_response' => 'original',
                'webp-express-configured' => true,
            ];

            $ctx = new MigrationContext(false);
            (new \WebPExpress\Migrations\Steps\Migrate1())->up($ctx);

            $this->assertFalse($ctx->abortRequested);
            $this->assertIsArray($ctx->config);
            // Source options must still exist until the config is persisted.
            $this->assertArrayHasKey('webp_express_converters', $GLOBALS['we_test_options']);
            $this->assertArrayHasKey('webp-express-configured', $GLOBALS['we_test_options']);

            $this->assertTrue($ctx->saveConfig());
            $ctx->runPostPersistActions();

            $this->assertArrayNotHasKey('webp_express_converters', $GLOBALS['we_test_options']);
            $this->assertArrayNotHasKey('webp-express-configured', $GLOBALS['we_test_options']);

            \WebPExpress\FileHelper::rrmdir($base);
        }

        public function testMigrate1FolderFailureIsQueuedThroughContext()
        {
            $blocker = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-migrate1-blocker-' . uniqid();
            file_put_contents($blocker, 'x');
            define('WP_CONTENT_DIR', $blocker . '/wp-content');
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];

            $ctx = new MigrationContext(false);
            (new \WebPExpress\Migrations\Steps\Migrate1())->up($ctx);
            $ctx->flushMessages();

            $this->assertTrue($ctx->abortRequested);
            $messages = \WebPExpress\State::getState('pendingMessages', []);
            $this->assertCount(1, $messages);
            $this->assertSame('error', $messages[0]['level']);
            $this->assertStringContainsString('create a directory "webp-express"', $messages[0]['message']);

            @unlink($blocker);
        }

        public function testClampedFutureMigrationVersionStillConvergesConfigAndSnapshot()
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-clamp-' . uniqid();
            define('WP_CONTENT_DIR', $base . '/wp-content');
            $configDir = WP_CONTENT_DIR . '/webp-express/config';
            mkdir($configDir, 0777, true);

            $GLOBALS['we_test_site_options'] = [
                'webp-express-config-hash' => 'testhash',
            ];
            $GLOBALS['we_test_options'] = [];
            \WebPExpress\State::setState('configured', true);
            $GLOBALS['we_test_options']['webp-express-migration-version'] = '21';
            file_put_contents($configDir . '/config.testhash.json', json_encode([
                'operation-mode' => 'cdn-friendly',
                'environment-when-config-was-saved' => [
                    'document-root' => '/var/www/site',
                ],
            ]));

            if (!defined('WEBPEXPRESS_MIGRATION_VERSION')) {
                define('WEBPEXPRESS_MIGRATION_VERSION', '20');
            }
            require dirname(__DIR__, 2) . '/lib/migrate/migrate.php';

            $this->assertSame('20', $GLOBALS['we_test_options']['webp-express-migration-version']);
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertSame('cdn-friendly', $stored['operation-mode']);
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);
            $this->assertSame(
                ['document-root' => '/var/www/site'],
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );

            \WebPExpress\FileHelper::rrmdir($base);
        }

        /**
         * Full runner path from a 0.x install: raw options -> Migrate1
         * through Migrate20, per-step persist, post-persist cleanup,
         * and the current-release Gd notice must survive to the end.
         */
        public function testFullMigrationChainFromLegacyVersionZero()
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-chain0-' . uniqid();
            define('WP_CONTENT_DIR', $base . '/wp-content');
            define('ABSPATH', $base . '/');
            define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
            define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            mkdir(WP_CONTENT_DIR . '/uploads', 0777, true);
            mkdir(WP_CONTENT_DIR . '/themes', 0777, true);
            mkdir(WP_PLUGIN_DIR, 0777, true);

            $GLOBALS['we_test_site_options'] = [
                'webp-express-config-hash' => 'testhash',
            ];
            $GLOBALS['we_test_scheduled_events'] = [];
            $GLOBALS['we_test_options'] = [
                'webp-express-configured' => true,
                'webp_express_converters' => json_encode([['converter' => 'gd', 'id' => 'gd']]),
                'webp_express_image_types_to_convert' => 3,
                'webp_express_max_quality' => 80,
                'webp_express_failure_response' => 'original',
            ];

            if (!defined('WEBPEXPRESS_MIGRATION_VERSION')) {
                define('WEBPEXPRESS_MIGRATION_VERSION', '20');
            }
            require dirname(__DIR__, 2) . '/lib/migrate/migrate.php';

            $this->assertSame('20', $GLOBALS['we_test_options']['webp-express-migration-version']);
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertIsArray($stored);
            $this->assertSame('varied-image-responses', $stored['operation-mode']);
            $this->assertArrayHasKey('cache-control-custom', $stored);
            $this->assertArrayHasKey('scope', $stored);
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);

            // Migrate1 post-persist cleanup ran after the config was saved.
            $this->assertArrayNotHasKey('webp_express_converters', $GLOBALS['we_test_options']);
            $this->assertArrayNotHasKey('webp-express-configured', $GLOBALS['we_test_options']);

            // Finalizer deferred regeneration because capability tests are unknown.
            $this->assertArrayHasKey('webp-express-regeneration-pending', $GLOBALS['we_test_site_options']);

            // The current-release notice queued at Migrate18 survived Migrate20.
            $this->assertContains(
                '0.26.0/gd-lossless',
                \WebPExpress\State::getState('dismissableGlobalMessageIds', [])
            );

            \WebPExpress\FileHelper::rrmdir($base);
        }

        /**
         * Full runner path from released 0.25.19 (stored version 17):
         * config file -> database, Migrate18 through Migrate20, deferred
         * regeneration and the current-release Gd notice.
         */
        public function testMigrate9RenamesBothEwwwKeys()
        {
            $config = \WebPExpress\Config::fix([
                'operation-mode' => 'varied-image-responses',
                'converters' => [
                    [
                        'converter' => 'ewww',
                        'options' => [
                            'key' => 'primary-key',
                            'key-2' => 'backup-key',
                        ],
                    ],
                ],
            ], false, true);
            $ctx = new MigrationContext($config);

            (new \WebPExpress\Migrations\Steps\Migrate9())->up($ctx);

            $ewww = null;
            foreach ($ctx->config['converters'] as $converter) {
                if (isset($converter['converter']) && $converter['converter'] == 'ewww') {
                    $ewww = $converter;
                    break;
                }
            }
            $this->assertIsArray($ewww);
            $this->assertSame('primary-key', $ewww['options']['api-key']);
            $this->assertSame('backup-key', $ewww['options']['api-key-2']);
            $this->assertArrayNotHasKey('key', $ewww['options']);
            $this->assertArrayNotHasKey('key-2', $ewww['options']);
        }

        public function testFullMigrationChainFromVersion17()
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-chain17-' . uniqid();
            define('WP_CONTENT_DIR', $base . '/wp-content');
            define('ABSPATH', $base . '/');
            define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
            define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            $configDir = WP_CONTENT_DIR . '/webp-express/config';
            mkdir($configDir, 0777, true);
            mkdir(WP_CONTENT_DIR . '/uploads', 0777, true);
            mkdir(WP_CONTENT_DIR . '/themes', 0777, true);
            mkdir(WP_PLUGIN_DIR, 0777, true);

            $GLOBALS['we_test_site_options'] = [
                'webp-express-config-hash' => 'testhash',
            ];
            $GLOBALS['we_test_scheduled_events'] = [];
            $GLOBALS['we_test_options'] = [];
            \WebPExpress\State::setState('configured', true);
            $GLOBALS['we_test_options']['webp-express-migration-version'] = '17';
            $capabilityTests = [
                'modRewriteWorking' => true,
                'passThroughEnvWorking' => true,
            ];
            $legacyPaths = [
                'wod-url-path' => 'wp-content/plugins/webp-express/wod/webp-on-demand.php',
                'image-roots' => [
                    ['id' => 'uploads', 'rel-path' => 'wp-content/uploads'],
                ],
            ];
            file_put_contents($configDir . '/config.testhash.json', json_encode([
                'operation-mode' => 'varied-image-responses',
                'image-types' => 3,
                'fail' => 'original',
                'converters' => [
                    ['converter' => 'gd', 'options' => ['skip-pngs' => false]],
                ],
                // Legacy placements normalized by the #694 migrator.
                'base-htaccess-on-these-capability-tests' => $capabilityTests,
                'document-root' => '/var/www/site',
                'paths-used-in-htaccess' => $legacyPaths,
            ]));

            if (!defined('WEBPEXPRESS_MIGRATION_VERSION')) {
                define('WEBPEXPRESS_MIGRATION_VERSION', '20');
            }
            require dirname(__DIR__, 2) . '/lib/migrate/migrate.php';

            $this->assertSame('20', $GLOBALS['we_test_options']['webp-express-migration-version']);
            $stored = $GLOBALS['we_test_site_options']['webp-express-config'];
            $this->assertIsArray($stored);
            $this->assertSame('varied-image-responses', $stored['operation-mode']);
            // Machine state was moved out of the stored config.
            $this->assertArrayNotHasKey('base-htaccess-on-these-capability-tests', $stored);
            $this->assertArrayNotHasKey('document-root', $stored);
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $stored);
            $this->assertArrayNotHasKey('environment-when-config-was-saved', $stored);

            $this->assertArrayNotHasKey('webp-express-environment-snapshot', $GLOBALS['we_test_site_options']);
            $foundation = $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'];
            $this->assertSame('/var/www/site', $foundation['document-root']);
            $this->assertSame($capabilityTests, $foundation['capability-tests']);
            $this->assertSame($legacyPaths['wod-url-path'], $foundation['wod-url-path']);
            $this->assertSame($legacyPaths['image-roots'], $foundation['image-roots']);
            $this->assertArrayNotHasKey('paths-used-in-htaccess', $foundation);

            // With capability results known, the finalizer writes wod-options
            // immediately (publishing the historical key for the scripts) and
            // still defers .htaccess regeneration requested by Migrate20.
            $wodFile = $configDir . '/wod-options.testhash.json';
            $this->assertFileExists($wodFile);
            $wodOptions = json_decode(file_get_contents($wodFile), true);
            $this->assertSame(
                $capabilityTests,
                $wodOptions['wod']['base-htaccess-on-these-capability-tests']
            );
            // The generated wod-options file uses the new image-root schema
            // (#696): abs-path is always present. The stored foundation above
            // still carries the legacy values verbatim until regeneration
            // succeeds and re-stamps it.
            foreach ($wodOptions['wod']['image-roots'] as $rootDef) {
                $this->assertArrayHasKey('abs-path', $rootDef);
            }
            $this->assertArrayHasKey('webp-express-regeneration-pending', $GLOBALS['we_test_site_options']);

            $this->assertContains(
                '0.26.0/gd-lossless',
                \WebPExpress\State::getState('dismissableGlobalMessageIds', [])
            );

            \WebPExpress\FileHelper::rrmdir($base);
        }

        public function testMigrate20RequestsRegenerationWithoutReStampingFoundation()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];
            $legacyFoundation = [
                'document-root' => '/old/root',
                'image-roots' => [
                    ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
                ],
            ];
            $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation'] = $legacyFoundation;

            $ctx = new MigrationContext(['operation-mode' => 'varied-image-responses']);
            (new \WebPExpress\Migrations\Steps\Migrate20())->up($ctx);

            $this->assertTrue($ctx->needsHtaccessRegeneration);
            $this->assertTrue($ctx->needsWodOptionsRegeneration);
            // Values are historical baseline data - never converted in place.
            $this->assertSame(
                $legacyFoundation,
                $GLOBALS['we_test_site_options']['webp-express-runtime-config-foundation']
            );
        }
    }
}
