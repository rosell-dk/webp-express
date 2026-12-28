<?php

namespace {
    /*
     * Minimal multisite WordPress stubs for the WebP Express classes used
     * below. Same shape as in SymlinkedContentDirTest - they read the
     * constants at call time, and the constants are defined inside the test
     * method, because this test needs its own fixture values and a multisite
     * blog context - hence a separate process.
     *
     * The wp_upload_dir() stub mirrors WordPress: blog 1 gets the main
     * uploads dir, any other blog gets ".../uploads/sites/<id>". That
     * asymmetry is what makes this test red before the #612 fix.
     */
    if (!function_exists('is_multisite')) {
        function is_multisite()
        {
            return true;
        }
    }

    if (!function_exists('get_current_blog_id')) {
        function get_current_blog_id()
        {
            return isset($GLOBALS['we_test_blog_id']) ? $GLOBALS['we_test_blog_id'] : 1;
        }
    }

    if (!function_exists('get_main_site_id')) {
        function get_main_site_id()
        {
            return 1;
        }
    }

    if (!function_exists('switch_to_blog')) {
        function switch_to_blog($blogId)
        {
            if (!isset($GLOBALS['we_test_blog_stack'])) {
                $GLOBALS['we_test_blog_stack'] = [];
            }
            $GLOBALS['we_test_blog_stack'][] = get_current_blog_id();
            $GLOBALS['we_test_blog_id'] = $blogId;
        }
    }

    if (!function_exists('restore_current_blog')) {
        function restore_current_blog()
        {
            if (isset($GLOBALS['we_test_blog_stack']) && count($GLOBALS['we_test_blog_stack']) > 0) {
                $GLOBALS['we_test_blog_id'] = array_pop($GLOBALS['we_test_blog_stack']);
            }
        }
    }

    if (!function_exists('wp_upload_dir')) {
        function wp_upload_dir($time = null, $create_dir = true)
        {
            $blogId = isset($GLOBALS['we_test_blog_id']) ? $GLOBALS['we_test_blog_id'] : 1;
            $basedir = WP_CONTENT_DIR . '/uploads';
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
            return ABSPATH;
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

    if (!function_exists('get_option')) {
        function get_option($option, $default = false)
        {
            return $default;
        }
    }

    if (!function_exists('update_option')) {
        function update_option($option, $value, $autoload = null)
        {
            return true;
        }
    }
}

namespace WebPExpressTests {
    use PHPUnit\Framework\TestCase;
    use WebPExpress\ConvertHelperIndependent;
    use WebPExpress\DestinationOptions;
    use WebPExpress\ImageRoots;
    use WebPExpress\Paths;

    /**
     * The #612 multisite convention, settled with the maintainer: the cache
     * path of a sub-site image must contain sites/<id>, because wp_upload_dir()
     * includes sites/<id> for the current blog and every consumer must agree
     * on where a conversion lands.
     *
     * The mechanism: on multisite, the uploads image root is always the MAIN
     * site's uploads dir, so sites/<id> flows through the relative path.
     * Before the fix, uploads consumers recomputed the root in the current
     * blog context (uploads/sites/<id>), while the .htaccess rules and the
     * stored def were frozen at save time in whatever context saved them -
     * so sub-site conversions landed at a path nobody delivered from, and
     * deletions missed the delivered files.
     *
     * The test defines its own WordPress constants and multisite stubs
     * (HTAccessRulesTest defines different values for both), so the test
     * method runs in a separate process. PHPUnit only honors process
     * isolation on the method docblock - hence the annotations below.
     */
    class MultisiteUploadsRootTest extends TestCase
    {
        private $base;
        private $previousDocumentRoot;

        /**
         * @runInSeparateProcess
         * @preserveGlobalState disabled
         */
        public function testUploadsRootIsMainSiteUploadsOnMultisiteSubsite()
        {
            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-multisite-' . uniqid();
            $this->base = $base;
            $site = $base . '/site';
            $content = $site . '/wp-content';
            $mainUploads = $content . '/uploads';
            $subUploads = $mainUploads . '/sites/4';
            $cache = $content . '/webp-express';

            mkdir($subUploads . '/2026/01', 0777, true);
            mkdir($content . '/themes', 0777, true);
            mkdir($content . '/plugins/webp-express', 0777, true);
            mkdir($cache, 0777, true);
            file_put_contents($subUploads . '/2026/01/photo.jpg', 'x');

            if (!defined('ABSPATH')) {
                define('ABSPATH', $site . '/');
            }
            if (!defined('WP_CONTENT_DIR')) {
                define('WP_CONTENT_DIR', $content);
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', $content . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN')) {
                define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            }
            if (!defined('WEBPEXPRESS_PLUGIN_DIR')) {
                define('WEBPEXPRESS_PLUGIN_DIR', WP_PLUGIN_DIR . '/webp-express');
            }

            $this->previousDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;
            $_SERVER['DOCUMENT_ROOT'] = $site;

            // The sub-site context: blog 4, whose wp_upload_dir() ends with sites/4.
            $GLOBALS['we_test_blog_id'] = 4;
            $GLOBALS['we_test_blog_stack'] = [];

            // ---- 1. The uploads root is the main site's, in any blog context ----
            $this->assertSame(
                $mainUploads,
                str_replace('\\', '/', Paths::getUploadDirAbs()),
                'on multisite, getUploadDirAbs() must return the main uploads dir, not uploads/sites/<id> (#612)'
            );
            $this->assertSame(
                'http://example.com/wp-content/uploads',
                Paths::getUploadUrl(),
                'on multisite, getUploadUrl() must return the main uploads url, not .../uploads/sites/<id> (#612)'
            );

            $def = Paths::getImageRootsDefForSelectedIds(['uploads']);
            $def = $def[0];
            $this->assertSame('http://example.com/wp-content/uploads', $def['url']);
            $defAbs = isset($def['abs-path'])
                ? str_replace('\\', '/', $def['abs-path'])
                : $site . '/' . $def['rel-path'];
            $this->assertSame(
                $mainUploads,
                $defAbs,
                'the fresh uploads image-root def must be rooted at the main uploads dir (#612)'
            );

            // Switching to the main blog inside Paths must be balanced.
            $this->assertSame(4, get_current_blog_id(), 'the blog context must be restored after taking the main uploads dir');

            // ---- 2. destinationRoot() must not append sites/<id> ----
            // sites/<id> can come from the root append or from the rel-path -
            // never both. With the uploads root main-based, the caller's
            // rel-path already yields sites/4/... (the doubling rule).
            $separateOptions = new DestinationOptions(false, false, false, ['uploads']);
            $separateRoot = Paths::destinationRoot('uploads', $separateOptions);
            $this->assertSame(
                'http://example.com/wp-content/webp-express/webp-images/uploads',
                $separateRoot['url'],
                'destinationRoot() must not append sites/<id> to the image-roots destination root (#612)'
            );
            $this->assertStringNotContainsString('sites/4', str_replace('\\', '/', $separateRoot['abs-path']));

            $mingledOptions = new DestinationOptions(true, false, false, ['uploads']);
            $mingledRoot = Paths::destinationRoot('uploads', $mingledOptions);
            $this->assertSame(
                $mainUploads,
                str_replace('\\', '/', $mingledRoot['abs-path']),
                'the mingled destination root must be the main uploads dir (#612)'
            );
            $this->assertSame('http://example.com/wp-content/uploads', $mingledRoot['url']);

            // ---- 3. The convention end to end ----
            // A sub-site source, converted against the main-rooted def, lands
            // at the sited cache path - the path the .htaccess rules (anchored
            // on the main uploads dir) look for.
            $imageRoots = new ImageRoots([
                ['id' => 'uploads', 'url' => 'http://example.com/wp-content/uploads', 'abs-path' => $mainUploads],
            ]);
            $destination = ConvertHelperIndependent::getDestination(
                $subUploads . '/2026/01/photo.jpg',
                'separate',
                'append',
                $cache,
                $mainUploads,
                false,
                $imageRoots
            );
            $this->assertSame(
                $cache . '/webp-images/uploads/sites/4/2026/01/photo.jpg.webp',
                str_replace('\\', '/', $destination),
                'a sub-site conversion must land at the sites/<id> cache path (#612)'
            );
        }

        protected function tearDown(): void
        {
            if ($this->previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
            }
            unset($GLOBALS['we_test_blog_id'], $GLOBALS['we_test_blog_stack']);

            if ($this->base === null) {
                return;
            }
            $this->removeDir($this->base);
        }

        private function removeDir($dir)
        {
            if (!is_dir($dir)) {
                return;
            }
            foreach (scandir($dir) as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_link($path)) {
                    unlink($path);
                } elseif (is_dir($path)) {
                    $this->removeDir($path);
                } else {
                    @unlink($path);
                }
            }
            @rmdir($dir);
        }
    }
}
