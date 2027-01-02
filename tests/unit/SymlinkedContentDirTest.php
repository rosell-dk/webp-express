<?php

namespace {
    /*
     * Minimal WordPress stubs for the WebP Express classes used below.
     * Same shape as in HTAccessRulesTest - they read the constants at call
     * time, so the two files can coexist in one process. The constants,
     * however, are defined inside the test method (see below), because this
     * test needs its own fixture values and therefore runs in a separate
     * process.
     */
    if (!function_exists('is_multisite')) {
        function is_multisite()
        {
            return false;
        }
    }

    if (!function_exists('get_option')) {
        function get_option($option, $default = false)
        {
            if ($option === 'webp-express-config-hash') {
                return 'test-config-hash';
            }
            return $default;
        }
    }

    if (!function_exists('update_option')) {
        function update_option($option, $value, $autoload = null)
        {
            return true;
        }
    }

    if (!function_exists('get_home_path')) {
        function get_home_path()
        {
            return ABSPATH;
        }
    }

    if (!function_exists('wp_upload_dir')) {
        function wp_upload_dir($time = null, $create_dir = true)
        {
            return [
                'basedir' => WP_CONTENT_DIR . '/uploads',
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
    use WebPExpress\HTAccessRules;
    use WebPExpress\Paths;
    use WebPExpress\SanityCheck;

    /**
     * The #335 shape: `wp-content` is a symlink inside the document root,
     * but WP_CONTENT_DIR is set to the physical path - which is outside the
     * document root.
     *
     * This used to be the unsolved case ("we do not know what the unresolved
     * symlink is"). It is now handled by design: no rel-path can be computed
     * for the physical dirs, so their image-root definitions carry abs-path
     * only (the rel-path decision is per root since #696; the index root,
     * which is beneath the document root, still carries rel-path) and the
     * destination structure falls back to image-roots.
     * These tests verify that fallback end to end. (The one known
     * degradation this test used to pin - direct delivery never firing
     * because the rules anchored on the physical spelling - was lifted by
     * phase 6's URL-anchored capture; see the comments in section 2.)
     *
     * The test defines its own WordPress constants (HTAccessRulesTest defines
     * different values for the same ones), so the test method runs in a
     * separate process. The symlink parts require Unix - run in Docker/WSL.
     */
    class SymlinkedContentDirTest extends TestCase
    {
        private $base;
        private $docRoot;
        private $contentPhysical;
        private $uploadsPhysical;
        private $previousDocumentRoot;

        /**
         * @return array  The capability-test results, in the shape HTAccessRules expects.
         */
        private function capabilityTests()
        {
            return [
                'modHeaderWorking' => true,
                'passThroughHeaderWorking' => true,
                'passThroughEnvWorking' => true,
                'canRunTestScriptInWOD' => true,
                'canRunTestScriptInWOD2' => true,
            ];
        }

        /**
     * The #335 shape, end to end. PHPUnit only honors process isolation on
     * the method docblock - hence the annotations below (this class needs
     * its own WordPress constants, and HTAccessRulesTest defines others).
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFallbackForSymlinkedContentDirWithPhysicalPath()
        {
            if (DIRECTORY_SEPARATOR !== '/') {
                $this->markTestSkipped('This symlink fixture requires a Unix-like filesystem.');
            }

            $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/we-symcontent-' . uniqid();
            $this->base = $base;
            $this->docRoot = $base . '/site';
            $this->contentPhysical = $base . '/disk/the-content';
            $this->uploadsPhysical = $this->contentPhysical . '/uploads';

            // The #335 setup: wp-content symlinked inside the document root,
            // WP_CONTENT_DIR pointing to the physical dir outside it.
            mkdir($this->docRoot, 0777, true);
            mkdir($this->uploadsPhysical, 0777, true);
            mkdir($this->contentPhysical . '/themes', 0777, true);
            mkdir($this->contentPhysical . '/plugins', 0777, true);
            symlink($this->contentPhysical, $this->docRoot . '/wp-content');
            file_put_contents($this->uploadsPhysical . '/img.jpg', 'x');

            if (!defined('ABSPATH')) {
                define('ABSPATH', $this->docRoot . '/');
            }
            if (!defined('WP_CONTENT_DIR')) {
                define('WP_CONTENT_DIR', $this->contentPhysical);
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', $this->contentPhysical . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN')) {
                define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            }
            if (!defined('WEBPEXPRESS_PLUGIN_DIR')) {
                define('WEBPEXPRESS_PLUGIN_DIR', WP_PLUGIN_DIR . '/webp-express');
            }

            $this->previousDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;
            $_SERVER['DOCUMENT_ROOT'] = $this->docRoot;

            // ---- 1. The document root cannot be used ----
            // No rel-path can be computed for the physical dirs, so those defs
            // are abs-path only and the structure falls back to image-roots.
            // The index root IS beneath the document root, and since #696 the
            // rel-path decision is per root.
            $this->assertFalse(Paths::canUseDocRootForRelPaths());
            $this->assertFalse(Paths::canUseDocRootForStructuringCacheDir());

            $def = Paths::getImageRootsDefForSelectedIds(Paths::getImageRootIds());
            foreach ($def as $rootDef) {
                $this->assertArrayHasKey('abs-path', $rootDef, 'def for ' . $rootDef['id'] . ' must have abs-path');
                if ($rootDef['id'] === 'index') {
                    $this->assertSame('.', $rootDef['rel-path']);
                } else {
                    $this->assertArrayNotHasKey('rel-path', $rootDef, 'def for ' . $rootDef['id'] . ' must not have rel-path');
                }
            }

            // ---- 2. The .htaccess generation honors the fallback ----
            // The config below says doc-root (the default for a site that was
            // configured before the change); the generation must override it.
            $config = [
                'operation-mode' => 'varied-image-responses',
                'redirect-to-existing-in-htaccess' => true,
                'enable-redirection-to-converter' => true,
                'enable-redirection-to-webp-realizer' => false,
                'only-redirect-to-converter-for-webp-enabled-browsers' => true,
                'destination-folder' => 'separate',
                'destination-extension' => 'append',
                'destination-structure' => 'doc-root',
                'image-types' => 3,
                'prevent-using-webps-larger-than-original' => false,
                'cache-control' => 'no-header',
                'scope' => ['uploads'],
                'base-htaccess-on-these-capability-tests' => $this->capabilityTests(),
            ];
            $rules = HTAccessRules::generateHTAccessRulesFromConfigObj($config, 'uploads', true, true);

            // Phase 6 (#663): the source capture is anchored on %{REQUEST_URI}
            // with the uploads URL prefix - no absolute filesystem spelling,
            // so it matches however the request path is spelled (here: through
            // the symlink). This replaces the old abs-anchored capture, which
            // could never match on this setup (the pinned degradation this
            // test used to document - now lifted).
            $this->assertStringContainsString(
                'RewriteCond %{REQUEST_URI} (?i)(/' . preg_quote('wp-content/uploads') . '/)(.*)(\.jpe?g|\.png)$',
                $rules
            );
            // ... but the cache check's absolute arm still carries the physical
            // spelling (that is what the -f test needs here: the file exists
            // at the physical path), and no %{DOCUMENT_ROOT} token arm is
            // emitted (no rel-path from the document root can be calculated).
            $escapedPhysicalCache = str_replace(' ', '\\ ', $this->contentPhysical . '/webp-express/webp-images/uploads');
            $this->assertStringContainsString(
                'RewriteCond ' . $escapedPhysicalCache . '/%2%3.webp -f',
                $rules
            );
            $this->assertStringNotContainsString(
                '%{DOCUMENT_ROOT}/wp-content/webp-express/webp-images/uploads/',
                $rules
            );
            // ... and not the doc-root shape either
            $this->assertStringNotContainsString(
                '%{DOCUMENT_ROOT}/wp-content/webp-express/webp-images/doc-root/',
                $rules
            );

            // The docroot spelling itself is not embedded anywhere (it could
            // not be matched by REQUEST_FILENAME - which no longer matters
            // for the capture, but the absolute arms keep the physical one).
            $this->assertStringNotContainsString($this->docRoot . '/wp-content', $rules);

            // ---- 3. The PHP chain compensates ----
            // A source spelled through the symlink is accepted against the
            // physical root, because the membership check expands symlinks.
            // This is why converting and serving on demand works on this setup.
            $sourceThroughSymlink = $this->docRoot . '/wp-content/uploads/img.jpg';
            $this->assertTrue(is_file($sourceThroughSymlink));
            $this->assertSame(
                $sourceThroughSymlink,
                SanityCheck::absFileInOneOfTheseRoots($sourceThroughSymlink, [$this->uploadsPhysical])
            );
        }

        protected function tearDown(): void
        {
            if ($this->previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
            }

            if ($this->base === null) {
                return;
            }
            if (@is_link($this->docRoot . '/wp-content')) {
                unlink($this->docRoot . '/wp-content');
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
