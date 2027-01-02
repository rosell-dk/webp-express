<?php

namespace {
    if (!function_exists('is_multisite')) {
        function is_multisite() { return false; }
    }
    if (!function_exists('get_site_option')) {
        function get_site_option($option, $default = false) {
            return isset($GLOBALS['we_test_site_options'][$option]) ? $GLOBALS['we_test_site_options'][$option] : $default;
        }
    }
    if (!function_exists('update_site_option')) {
        function update_site_option($option, $value) {
            $GLOBALS['we_test_site_options'][$option] = $value;
            return true;
        }
    }
    if (!function_exists('get_option')) {
        function get_option($option, $default = false) {
            return isset($GLOBALS['we_test_options'][$option]) ? $GLOBALS['we_test_options'][$option] : $default;
        }
    }
    if (!function_exists('update_option')) {
        function update_option($option, $value, $autoload = null) {
            $GLOBALS['we_test_options'][$option] = $value;
            return true;
        }
    }
    if (!function_exists('delete_option')) {
        function delete_option($option) { unset($GLOBALS['we_test_options'][$option]); return true; }
    }
    if (!function_exists('delete_site_option')) {
        function delete_site_option($option) { unset($GLOBALS['we_test_site_options'][$option]); return true; }
    }
}

namespace WebPExpressTests {

    use PHPUnit\Framework\TestCase;
    use WebPExpress\AlterHtmlHelper;
    use WebPExpress\AlterHtmlInit;

    class AlterHtmlGroupedConfigTest extends TestCase
    {
        private function setUpGroupedConfig($enabled)
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-alterhtml-' . uniqid();
            $content = $base . '/wp-content';
            mkdir($content . '/webp-express/config', 0777, true);
            if (!defined('WP_CONTENT_DIR')) {
                define('WP_CONTENT_DIR', $content);
            }
            $GLOBALS['we_test_site_options'] = [
                'webp-express-config' => [
                    'operation-mode' => 'varied-image-responses',
                    'destination-folder' => 'cache',
                    'destination-structure' => 'image-roots',
                    'destination-extension' => 'set',
                    'scope' => ['uploads'],
                    'image-types' => 3,
                    'prevent-using-webps-larger-than-original' => true,
                    'alter-html' => [
                        'enabled' => $enabled,
                        'replacement' => 'picture',
                        'hooks' => 'content-hooks',
                        'only-for-webps-that-exists' => true,
                        'only-for-webp-enabled-browsers' => false,
                        'hostname-aliases' => [],
                    ],
                ],
            ];
            // Stale mirrors from the pre-#668 scheme must be ignored.
            $GLOBALS['we_test_options'] = [
                'webp-express-alter-html' => !$enabled,
                'webp-express-alter-html-options' => json_encode(['scope' => ['themes'], 'only-for-webps-that-exists' => false]),
                'webp-express-config-hash' => '0123456789abcdef0123456789abcdef',
                'webp-express-config-migrated-cve-2025-11379' => true,
            ];
            AlterHtmlInit::$config = null;
            AlterHtmlInit::$options = null;
            AlterHtmlHelper::$options = null;
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testEnabledFollowsGroupedConfigAndIgnoresMirror()
        {
            $this->setUpGroupedConfig(true);
            $this->assertTrue(AlterHtmlInit::isEnabled());
            $config = AlterHtmlInit::getConfig();
            $this->assertSame('picture', $config['alter-html']['replacement']);
            $this->assertSame(['uploads'], $config['scope']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testDisabledFollowsGroupedConfigAndIgnoresMirror()
        {
            $this->setUpGroupedConfig(false);
            $this->assertFalse(AlterHtmlInit::isEnabled());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testHelperOptionsKeepGroupedShape()
        {
            $this->setUpGroupedConfig(true);
            AlterHtmlHelper::getOptions();
            $this->assertSame(['uploads'], AlterHtmlHelper::$options['scope']);
            $this->assertTrue(AlterHtmlHelper::$options['alter-html']['only-for-webps-that-exists']);
            $this->assertArrayNotHasKey('only-for-webps-that-exists', AlterHtmlHelper::$options);
        }
    }
}
