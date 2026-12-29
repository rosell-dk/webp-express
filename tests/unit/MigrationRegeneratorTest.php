<?php

namespace {
    if (!function_exists('is_multisite')) {
        function is_multisite()
        {
            return false;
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
    if (!function_exists('get_site_option')) {
        function get_site_option($option, $default = false)
        {
            if (!empty($GLOBALS['we_test_throw_on_config_get']) && $option === 'webp-express-config') {
                throw new \Exception('simulated config failure');
            }
            if (!empty($GLOBALS['we_test_throw_error_on_config_get']) && $option === 'webp-express-config') {
                throw new \Error('simulated config error');
            }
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
}

namespace WebPExpressTests {

    use PHPUnit\Framework\TestCase;
    use WebPExpress\Messenger;
    use WebPExpress\MigrationRegenerator;
    use WebPExpress\State;

    require_once __DIR__ . '/../../lib/migrate/MigrationRegenerator.php';

    /**
     * #683: migrations flag a single regeneration that the runner
     * performs after the chain, and intermediate steps of a long
     * chain run with info/success messages suppressed.
     */
    class MigrationRegeneratorTest extends TestCase
    {
        protected function setUp(): void
        {
            parent::setUp();
            $GLOBALS['we_test_options'] = [];
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_throw_on_config_get'] = false;
            $GLOBALS['we_test_throw_error_on_config_get'] = false;
            State::setState('pendingMessages', []);
            MigrationRegenerator::clearPendingRegeneration();
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testRequestRegenerationPersistsAPendingFlagWithoutRegenerating()
        {
            $this->assertFalse(MigrationRegenerator::isRegenerationRequested());
            MigrationRegenerator::requestRegeneration();
            $this->assertTrue(MigrationRegenerator::isRegenerationRequested());
            $pending = MigrationRegenerator::getPendingRegeneration();
            $this->assertNotFalse($pending);
            $this->assertSame(0, $pending['attempts']);
            $this->assertLessThanOrEqual(time(), $pending['requested-at']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testPendingRegenerationIsNotDueInTheRequestThatRequestedIt()
        {
            $GLOBALS['we_test_site_options']['webp-express-regeneration-pending'] = [
                'requested-at' => time(),
                'attempts' => 0,
            ];
            $this->assertFalse(MigrationRegenerator::runPendingRegenerationIfDue());
            // Flag untouched: a later request will pick it up
            $this->assertNotFalse(MigrationRegenerator::getPendingRegeneration());
        }

        /**
         * The catch clauses must resolve to the global \Exception and
         * \Throwable, not WebPExpress\Exception / WebPExpress\Throwable
         * (#683 review). An exception during regeneration is contained
         * and counts as a failed attempt.
         *
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testRegenerationExceptionIsContainedAndCountsAnAttempt()
        {
            $GLOBALS['we_test_throw_on_config_get'] = true;

            $this->assertFalse(MigrationRegenerator::regenerateFromCron());
            $pending = MigrationRegenerator::getPendingRegeneration();
            $this->assertSame(1, $pending['attempts']);
            $this->assertTrue(empty($pending['failed']));
        }

        /**
         * PHP 7+ errors are caught by the \Throwable clause as well.
         *
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testRegenerationErrorIsContainedAndCountsAnAttempt()
        {
            $GLOBALS['we_test_throw_error_on_config_get'] = true;

            $this->assertFalse(MigrationRegenerator::regenerateFromCron());
            $pending = MigrationRegenerator::getPendingRegeneration();
            $this->assertSame(1, $pending['attempts']);
            $this->assertTrue(empty($pending['failed']));
        }

    }
}
