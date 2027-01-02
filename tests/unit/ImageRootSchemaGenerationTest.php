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
    use WebPExpress\Paths;

    /**
     * Generation-side schema tests (#696): abs-path is always emitted and
     * rel-path is decided per root, not all-or-nothing for the whole set.
     */
    class ImageRootSchemaGenerationTest extends TestCase
    {
        private $base;
        private $previousDocumentRoot;

        protected function setUp(): void
        {
            $this->previousDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;
            $this->base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/')
                . '/we-image-root-schema-' . uniqid();
        }

        protected function tearDown(): void
        {
            if ($this->previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
            }
            $this->removeDir($this->base);
        }

        private function removeDir($dir)
        {
            if (!file_exists($dir)) {
                return;
            }
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($dir);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testGenerationDecidesRelPathPerRoot()
        {
            $site = $this->base . '/site';
            $content = $this->base . '/content';
            mkdir($site, 0777, true);
            mkdir($content . '/uploads', 0777, true);
            mkdir($content . '/themes', 0777, true);
            mkdir($content . '/plugins', 0777, true);

            define('ABSPATH', $site . '/');
            define('WP_CONTENT_DIR', $content);
            define('WP_PLUGIN_DIR', $content . '/plugins');
            define('WEBPEXPRESS_PLUGIN_DIR', WP_PLUGIN_DIR . '/webp-express');
            $_SERVER['DOCUMENT_ROOT'] = $site;

            $defs = Paths::getImageRootsDefForSelectedIds(Paths::getImageRootIds());
            $byId = [];
            foreach ($defs as $def) {
                $this->assertArrayHasKey('abs-path', $def);
                $byId[$def['id']] = $def;
            }

            // The index root is beneath the document root - even though the
            // other roots are outside it, it still gets its rel-path.
            $this->assertSame($site, $byId['index']['abs-path']);
            $this->assertSame('.', $byId['index']['rel-path']);
            // The physical content dirs are outside the document root: abs only.
            foreach (['uploads', 'themes', 'plugins', 'wp-content'] as $rootId) {
                $this->assertArrayNotHasKey('rel-path', $byId[$rootId]);
            }
            $this->assertSame($content . '/uploads', $byId['uploads']['abs-path']);
            $this->assertSame($content, $byId['wp-content']['abs-path']);
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testGenerationEmitsBothPathsWhenRootsAreWithinDocumentRoot()
        {
            $site = $this->base . '/site';
            $content = $site . '/wp-content';
            mkdir($content . '/uploads', 0777, true);
            mkdir($content . '/themes', 0777, true);
            mkdir($content . '/plugins', 0777, true);

            define('ABSPATH', $site . '/');
            define('WP_CONTENT_DIR', $content);
            define('WP_PLUGIN_DIR', $content . '/plugins');
            define('WEBPEXPRESS_PLUGIN_DIR', WP_PLUGIN_DIR . '/webp-express');
            $_SERVER['DOCUMENT_ROOT'] = $site;

            $defs = Paths::getImageRootsDefForSelectedIds(Paths::getImageRootIds());
            $byId = [];
            foreach ($defs as $def) {
                $this->assertArrayHasKey('abs-path', $def);
                $this->assertArrayHasKey('rel-path', $def);
                $byId[$def['id']] = $def;
            }

            $this->assertSame('wp-content/uploads', $byId['uploads']['rel-path']);
            $this->assertSame('wp-content/themes', $byId['themes']['rel-path']);
            $this->assertSame('wp-content/plugins', $byId['plugins']['rel-path']);
            $this->assertSame('wp-content', $byId['wp-content']['rel-path']);
            $this->assertSame('.', $byId['index']['rel-path']);
        }
    }
}
