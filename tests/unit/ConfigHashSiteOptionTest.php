<?php

namespace {
    if (!function_exists('is_multisite')) {
        function is_multisite() { return true; }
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
    if (!function_exists('is_plugin_active_for_network')) {
        function is_plugin_active_for_network($plugin) { return false; }
    }
}

namespace WebPExpressTests {

    use PHPUnit\Framework\TestCase;
    use WebPExpress\Paths;

    class ConfigHashSiteOptionTest extends TestCase
    {
        private function setUpStores($site, $blog)
        {
            $GLOBALS['we_test_site_options'] = $site === null ? [] : ['webp-express-config-hash' => $site];
            $GLOBALS['we_test_options'] = $blog === null ? [] : ['webp-express-config-hash' => $blog];
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSiteOptionWinsOverPerBlogOption()
        {
            $this->setUpStores('aaaaaaaabbbbbbbbccccccccdddddddd', '11111111222222223333333344444444');
            $this->assertSame('aaaaaaaabbbbbbbbccccccccdddddddd', Paths::getConfigHash());
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testPerBlogHashIsAdoptedWhenSiteOptionIsEmpty()
        {
            $this->setUpStores(null, '11111111222222223333333344444444');
            $this->assertSame('11111111222222223333333344444444', Paths::getConfigHash());
            $this->assertSame('11111111222222223333333344444444', $GLOBALS['we_test_site_options']['webp-express-config-hash']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testHashIsGeneratedIntoSiteOptionWhenAbsentEverywhere()
        {
            $this->setUpStores(null, null);
            $hash = Paths::getConfigHash();
            $this->assertSame(32, strlen($hash));
            $this->assertSame($hash, $GLOBALS['we_test_site_options']['webp-express-config-hash']);
            $this->assertArrayNotHasKey('webp-express-config-hash', $GLOBALS['we_test_options']);
        }
    }
}
