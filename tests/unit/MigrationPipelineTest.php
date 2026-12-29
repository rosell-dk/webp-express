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
            for ($n = 1; $n <= 19; $n++) {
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
            // Queued by Migrate18 (0.26.0); flushed before Migrate19 runs.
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
    }
}
