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
    use WebPExpress\CacheMover;
    use WebPExpress\RuntimeConfigFoundation;

    /**
     * CacheMover::moveFromDocRootLayout() locates the old doc-root cache
     * folders through the stored image-root definitions (#696): it uses the
     * rel-path when present and derives it from abs-path + save-time document
     * root for legacy abs-path-only definitions.
     */
    class CacheMoverSchemaTest extends TestCase
    {
        private $base;
        private $site;
        private $content;

        protected function setUp(): void
        {
            $this->base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/')
                . '/we-cachemover-schema-' . uniqid();
            $this->site = $this->base . '/site';
            $this->content = $this->site . '/wp-content';
            mkdir($this->site, 0777, true);
            mkdir($this->content . '/uploads/2024', 0777, true);
            mkdir($this->content . '/themes', 0777, true);
            mkdir($this->content . '/plugins', 0777, true);
        }

        protected function tearDown(): void
        {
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

        private function prepareMoveFixture()
        {
            if (!defined('ABSPATH')) {
                define('ABSPATH', $this->site . '/');
            }
            if (!defined('WP_CONTENT_DIR')) {
                define('WP_CONTENT_DIR', $this->content);
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', $this->content . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN_DIR')) {
                define('WEBPEXPRESS_PLUGIN_DIR', WP_PLUGIN_DIR . '/webp-express');
            }
            $_SERVER['DOCUMENT_ROOT'] = '/no/longer/usable';

            $converted = $this->content . '/uploads/2024/photo.jpg';
            file_put_contents($converted, 'source');
            $oldCacheFile = $this->content
                . '/webp-express/webp-images/doc-root/wp-content/uploads/2024/photo.jpg.webp';
            mkdir(dirname($oldCacheFile), 0777, true);
            file_put_contents($oldCacheFile, 'webp');

            $GLOBALS['we_test_site_options'] = [];
        }

        private function newConfig()
        {
            return [
                'destination-folder' => 'separate',
                'destination-structure' => 'image-roots',
                'destination-extension' => 'append',
            ];
        }

        private function oldConfig()
        {
            return [
                'destination-folder' => 'separate',
                'destination-structure' => 'doc-root',
                'destination-extension' => 'append',
            ];
        }

        private function expectedNewFile()
        {
            return $this->content
                . '/webp-express/webp-images/uploads/2024/photo.jpg.webp';
        }

        private function oldFile()
        {
            return $this->content
                . '/webp-express/webp-images/doc-root/wp-content/uploads/2024/photo.jpg.webp';
        }

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testMovesUsingStoredRelPath()
        {
            $this->prepareMoveFixture();
            $GLOBALS['we_test_site_options'][RuntimeConfigFoundation::OPTION] = [
                'document-root' => $this->site,
                'image-roots' => [[
                    'id' => 'uploads',
                    'abs-path' => $this->content . '/uploads',
                    'rel-path' => 'wp-content/uploads',
                    'url' => 'http://example.com/wp-content/uploads',
                ]],
            ];

            list($moved, $failed) = CacheMover::moveFromDocRootLayout($this->newConfig(), $this->oldConfig());

            $this->assertSame([1, 0], [$moved, $failed]);
            $this->assertFileExists($this->expectedNewFile());
            $this->assertFileDoesNotExist($this->oldFile());
        }

        /**
         * Legacy abs-only defs used to be skipped; the rel-path is derived from
         * abs-path and the save-time document root.
         *
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testMovesLegacyAbsOnlyDefinitionUsingStoredDocumentRoot()
        {
            $this->prepareMoveFixture();
            $GLOBALS['we_test_site_options'][RuntimeConfigFoundation::OPTION] = [
                'document-root' => $this->site,
                'image-roots' => [[
                    'id' => 'uploads',
                    'abs-path' => $this->content . '/uploads',
                    'url' => 'http://example.com/wp-content/uploads',
                ]],
            ];

            list($moved, $failed) = CacheMover::moveFromDocRootLayout($this->newConfig(), $this->oldConfig());

            $this->assertSame([1, 0], [$moved, $failed]);
            $this->assertFileExists($this->expectedNewFile());
            $this->assertFileDoesNotExist($this->oldFile());
        }

        /**
         * An abs-only definition that cannot be located relative to the stored
         * document root is skipped safely.
         *
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testSkipsDefinitionThatCannotBeLocated()
        {
            $this->prepareMoveFixture();
            $GLOBALS['we_test_site_options'][RuntimeConfigFoundation::OPTION] = [
                'document-root' => '/somewhere/else',
                'image-roots' => [[
                    'id' => 'uploads',
                    'abs-path' => $this->content . '/uploads',
                    'url' => 'http://example.com/wp-content/uploads',
                ]],
            ];

            list($moved, $failed) = CacheMover::moveFromDocRootLayout($this->newConfig(), $this->oldConfig());

            $this->assertSame([0, 0], [$moved, $failed]);
            $this->assertFileExists($this->oldFile());
        }
    }
}
