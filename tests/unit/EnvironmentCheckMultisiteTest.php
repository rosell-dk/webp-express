<?php

namespace {
    /*
     * Minimal WordPress option stubs for the platform-change event storage
     * (#666). The event describes a network-wide recovery (one shared
     * config, one set of rules), so it is stored as a site option - the
     * stubs keep the site-option and per-blog option stores separate so
     * the tests can prove which one is written.
     *
     * Separate-process pattern, same as ConfigDatabaseStorageTest.
     */
    if (!function_exists('get_site_option')) {
        function get_site_option($option, $default = false)
        {
            return isset($GLOBALS['we_test_site_options'][$option]) ? $GLOBALS['we_test_site_options'][$option] : $default;
        }
    }

    if (!function_exists('update_site_option')) {
        function update_site_option($option, $value)
        {
            if (isset($GLOBALS['we_test_site_options'][$option]) && $GLOBALS['we_test_site_options'][$option] === $value) {
                // WordPress: false when the value did not change
                return false;
            }
            $GLOBALS['we_test_site_options'][$option] = $value;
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
    use WebPExpress\EnvironmentCheck;
    use WebPExpress\GeneratedFilesFoundation;

    class EnvironmentCheckMultisiteTest extends TestCase
    {
        private function readRepoFile($relPath)
        {
            $path = dirname(dirname(__DIR__)) . '/' . $relPath;
            $contents = file_get_contents($path);
            $this->assertNotFalse($contents, 'could not read ' . $relPath);
            return $contents;
        }

        /**
         * The gate that kept drift recovery off multisite (#666): the
         * blog-dependent snapshot it guarded against no longer exists
         * since the #612 destination convention. Source guard, because
         * runCheckAndRecover() is a thin WordPress wrapper - the pure
         * comparison logic is covered by EnvironmentSnapshotTest, and the
         * live multisite behaviour is covered by the docker scenarios.
         */
        public function testRunCheckAndRecoverHasNoMultisiteGate()
        {
            $source = $this->readRepoFile('lib/classes/EnvironmentCheck.php');
            $start = strpos($source, 'function runCheckAndRecover()');
            $this->assertNotFalse($start);
            $end = strrpos($source, '}');
            $this->assertNotFalse($end);
            $method = substr($source, $start, $end - $start);
            $this->assertSame(false, strpos($method, 'is_multisite()'), 'runCheckAndRecover() must not skip multisite');
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testPlatformChangeEventIsStoredAsSiteOption()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];

            $event = [
                'time' => 123,
                'changes' => ['the document root has changed (was the site moved?)'],
                'recovered' => true,
                'structure-flipped' => false,
                'moved' => 0,
                'failed-moving' => 0,
            ];
            EnvironmentCheck::storePlatformChangeEvent($event);

            $this->assertSame($event, $GLOBALS['we_test_site_options']['webp-express-platform-change-event']);
            $this->assertArrayNotHasKey('webp-express-platform-change-event', $GLOBALS['we_test_options']);
            $this->assertSame($event, EnvironmentCheck::getPlatformChangeEvent());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testGetPlatformChangeEventReturnsFalseWhenAbsent()
        {
            $GLOBALS['we_test_site_options'] = [];
            $this->assertFalse(EnvironmentCheck::getPlatformChangeEvent());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testFoundationIsStoredAsSiteOption()
        {
            $GLOBALS['we_test_site_options'] = [];
            $GLOBALS['we_test_options'] = [];
            $foundation = [
                'document-root' => '/var/www/site',
                'capability-tests' => ['modRewriteWorking' => true],
            ];

            $this->assertTrue(GeneratedFilesFoundation::saveFoundation($foundation));
            $this->assertSame(
                $foundation,
                $GLOBALS['we_test_site_options']['webp-express-generated-files-foundation']
            );
            $this->assertArrayNotHasKey(
                'webp-express-generated-files-foundation',
                $GLOBALS['we_test_options']
            );
        }

        /**
         * The dismissable notice reads the latest event at display time -
         * it must read the site option (via the helper), not the per-blog
         * Option helper, or a recovery triggered from a sub-site would
         * store the event where the main site admin never sees it.
         */
        public function testPlatformChangeNoticeReadsEventViaSiteOptionHelper()
        {
            $source = $this->readRepoFile('lib/dismissable-global-messages/general/platform-change-detected.php');
            $this->assertStringContainsString('EnvironmentCheck::getPlatformChangeEvent()', $source);
            $this->assertStringNotContainsString("Option::getOption('webp-express-platform-change-event'", $source);
        }
    }
}
