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
    use WebPExpress\Migrations\MigrationContext;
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
    }
}
