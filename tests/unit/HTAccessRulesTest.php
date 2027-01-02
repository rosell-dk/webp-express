<?php

namespace {
    /*
     * Minimal WordPress stubs for the WebP Express classes used below.
     *
     * They are only defined when WordPress is not loaded, so the test file can be
     * used both here and in a setup where WordPress happens to be available.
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

    class HTAccessRulesTest extends TestCase
    {
        private static $tempRoot;
        private static $siteRoot;
        private static $previousDocumentRoot;

        public static function setUpBeforeClass(): void
        {
            // Use a path containing a space, like the default Local (localwp.com)
            // path: "/Users/name/Local Sites/mysite/app/public".
            $tempBase = str_replace('\\', '/', realpath(sys_get_temp_dir()));
            self::$tempRoot = $tempBase . '/webp-express-htaccess-' . uniqid();
            self::$siteRoot = self::$tempRoot . '/Local Sites/example/app/public';

            $dirs = [
                self::$siteRoot . '/wp-content/uploads',
                self::$siteRoot . '/wp-content/themes',
                self::$siteRoot . '/wp-content/plugins/webp-express',
            ];
            foreach ($dirs as $dir) {
                if (!is_dir($dir)) {
                    mkdir($dir, 0777, true);
                }
            }

            if (!defined('ABSPATH')) {
                define('ABSPATH', self::$siteRoot . '/');
            }
            if (!defined('WP_CONTENT_DIR')) {
                define('WP_CONTENT_DIR', self::$siteRoot . '/wp-content');
            }
            if (!defined('WP_PLUGIN_DIR')) {
                define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
            }
            if (!defined('WEBPEXPRESS_PLUGIN')) {
                define('WEBPEXPRESS_PLUGIN', WP_PLUGIN_DIR . '/webp-express/webp-express.php');
            }
            if (!defined('WEBPEXPRESS_PLUGIN_DIR')) {
                define('WEBPEXPRESS_PLUGIN_DIR', WP_PLUGIN_DIR . '/webp-express');
            }

            self::$previousDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;
            $_SERVER['DOCUMENT_ROOT'] = self::$siteRoot;
        }

        public static function tearDownAfterClass(): void
        {
            if (self::$previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = self::$previousDocumentRoot;
            }

            self::removeDir(self::$tempRoot);
        }

        private static function removeDir($dir)
        {
            if (!is_dir($dir)) {
                return;
            }
            foreach (scandir($dir) as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . '/' . $item;
                if (is_dir($path)) {
                    self::removeDir($path);
                } else {
                    @unlink($path);
                }
            }
            @rmdir($dir);
        }

        private static function baseConfig()
        {
            return [
                'operation-mode' => 'varied-image-responses',
                'redirect-to-existing-in-htaccess' => true,
                'enable-redirection-to-converter' => false,
                'enable-redirection-to-webp-realizer' => false,
                'only-redirect-to-converter-for-webp-enabled-browsers' => true,
                'destination-folder' => 'separate',
                'destination-extension' => 'append',
                'destination-structure' => 'image-roots',
                'image-types' => 3,
                'prevent-using-webps-larger-than-original' => true,
                'cache-control' => 'no-header',
                'base-htaccess-on-these-capability-tests' => [
                    'modHeaderWorking' => true,
                    'passThroughHeaderWorking' => true,
                    'passThroughEnvWorking' => true,
                    'canRunTestScriptInWOD' => true,
                    'canRunTestScriptInWOD2' => true,
                ],
            ];
        }

        private static function escape($path)
        {
            return str_replace(' ', '\\ ', $path);
        }

        // ---- escapePathForHTAccess ----

        /**
         * @dataProvider pathEscapingProvider
         */
        public function testEscapePathForHTAccess($path, $expected)
        {
            $this->assertSame($expected, HTAccessRules::escapePathForHTAccess($path));
        }

        public function pathEscapingProvider()
        {
            return [
                'empty'           => ['', ''],
                'no spaces'       => ['/var/www/example', '/var/www/example'],
                'one space'       => ['/Users/name/Local Sites/site', '/Users/name/Local\\ Sites/site'],
                'several spaces'  => ['/a b/c d', '/a\\ b/c\\ d'],
                'space in file'   => ['/var/www/my image.jpg', '/var/www/my\\ image.jpg'],
                'server variable' => ['%{DOCUMENT_ROOT}', '%{DOCUMENT_ROOT}'],
            ];
        }

        // ---- generateHTAccessRulesFromConfigObj ----

        /**
         * @dataProvider documentRootSuffixProvider
         */
        public function testImageRootsModeUsesCorrectAbsolutePaths($documentRootSuffix)
        {
            $config = self::baseConfig();
            $config['destination-structure'] = 'image-roots';

            $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'];
            $_SERVER['DOCUMENT_ROOT'] = self::$siteRoot . $documentRootSuffix;
            try {
                $rules = HTAccessRules::generateHTAccessRulesFromConfigObj($config, 'uploads', true, true);
            } finally {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }

            // No occurrence of the raw path should be left anywhere in the rules.
            $this->assertStringNotContainsString('Local Sites', $rules);
            $this->assertStringContainsString('Local\\ Sites', $rules);

            // Phase 6 (#663): the capture is anchored on %{REQUEST_URI} + the
            // root's URL prefix (move-resilient), and the cache check has a
            // %{DOCUMENT_ROOT}-token arm OR-ed with the absolute spelling.
            // The absolute arm is still escaped (the site root has a space).
            $cacheDir = self::escape(self::$siteRoot . '/wp-content/webp-express/webp-images/uploads');
            $this->assertStringContainsString(
                'RewriteCond %{REQUEST_URI} (?i)(/' . preg_quote('wp-content/uploads') . '/)(.*)(\.jpe?g|\.png)$' . "\n" .
                '  RewriteCond %{DOCUMENT_ROOT}/wp-content/webp-express/webp-images/uploads/%2%3.webp -f [OR]' . "\n" .
                '  RewriteCond ' . $cacheDir . '/%2%3.webp -f',
                $rules
            );

            // Path used by the "webps bigger than source" check (token arm + absolute arm).
            $biggerThanSourceDir = self::escape(
                self::$siteRoot . '/wp-content/webp-express/webp-images-bigger-than-source/uploads'
            );
            $this->assertStringContainsString(
                'RewriteCond %{DOCUMENT_ROOT}/wp-content/webp-express/webp-images-bigger-than-source/uploads/%2%3.webp -f [OR]' . "\n" .
                '  RewriteCond ' . $biggerThanSourceDir . '/%2%3.webp -f',
                $rules
            );
        }

        public function documentRootSuffixProvider()
        {
            return [
                'without trailing slash' => [''],
                'with trailing slash' => ['/'],
            ];
        }

        /**
         * Same join check as above, but for the .htaccess placed in the site
         * root ("index") rather than the uploads dir - the rules embed the
         * site root itself plus the "index" cache dir.
         *
         * @dataProvider documentRootSuffixProvider
         */
        public function testImageRootsModeForIndexDirUsesCorrectAbsolutePaths($documentRootSuffix)
        {
            $config = self::baseConfig();
            $config['destination-structure'] = 'image-roots';

            $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'];
            $_SERVER['DOCUMENT_ROOT'] = self::$siteRoot . $documentRootSuffix;
            try {
                $rules = HTAccessRules::generateHTAccessRulesFromConfigObj($config, 'index', true, true);
            } finally {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }

            // Phase 6 (#663): the capture is anchored on %{REQUEST_URI}. For
            // the index root of a domain-root install the URL prefix is
            // just "/" (the home url path is empty in the stubs).
            $this->assertStringContainsString(
                'RewriteCond %{REQUEST_URI} (?i)(/)(.*)(\.jpe?g|\.png)$',
                $rules
            );

            $cacheDir = self::escape(self::$siteRoot . '/wp-content/webp-express/webp-images/index');
            $this->assertStringContainsString(
                'RewriteCond %{DOCUMENT_ROOT}/wp-content/webp-express/webp-images/index/%2%3.webp -f [OR]' . "\n" .
                '  RewriteCond ' . $cacheDir . '/%2%3.webp -f',
                $rules
            );

            $biggerThanSourceDir = self::escape(
                self::$siteRoot . '/wp-content/webp-express/webp-images-bigger-than-source/index'
            );
            $this->assertStringContainsString(
                'RewriteCond %{DOCUMENT_ROOT}/wp-content/webp-express/webp-images-bigger-than-source/index/%2%3.webp -f [OR]' . "\n" .
                '  RewriteCond ' . $biggerThanSourceDir . '/%2%3.webp -f',
                $rules
            );
        }

        /**
         * Mingled mode redirects to the webp next to the source and works
         * purely on %{REQUEST_FILENAME} / %1%2 - the absolute site path must
         * not appear in the rules at all.
         */
        public function testMingledRulesContainNoAbsolutePath()
        {
            $config = self::baseConfig();
            $config['destination-folder'] = 'mingled';
            $config['destination-structure'] = 'image-roots';
            $config['prevent-using-webps-larger-than-original'] = false;

            $rules = HTAccessRules::generateHTAccessRulesFromConfigObj($config, 'uploads', true, true);

            $this->assertStringContainsString('RewriteCond %1%2\.webp -f', $rules);
            $this->assertStringNotContainsString(self::$siteRoot, $rules);
        }

        public function testDocRootModeEscapesSpacesInRemainingAbsolutePaths()
        {
            $config = self::baseConfig();
            $config['destination-structure'] = 'doc-root';

            $rules = HTAccessRules::generateHTAccessRulesFromConfigObj($config, 'uploads', true, true);

            $this->assertStringNotContainsString('Local Sites', $rules);
            $this->assertStringContainsString('Local\\ Sites', $rules);

            // The cache dir is relative to document root, so its condition must not
            // contain the absolute path at all.
            $this->assertStringContainsString(
                'RewriteCond %{DOCUMENT_ROOT}/wp-content/webp-express/webp-images/doc-root/wp-content/uploads/$1.$2.webp -f',
                $rules
            );

            // The "webps bigger than source" rule (phase 6, #663): capture on
            // %{REQUEST_URI}, dummy check with a %{DOCUMENT_ROOT}-token arm
            // OR-ed with the (escaped) absolute spelling.
            $this->assertStringContainsString(
                'RewriteCond %{REQUEST_URI} (?i)(/' . preg_quote('wp-content/uploads') . '/)(.*)(\.jpe?g|\.png)$',
                $rules
            );

            $biggerThanSourceDir = self::escape(
                self::$siteRoot . '/wp-content/webp-express/webp-images-bigger-than-source/uploads'
            );
            $this->assertStringContainsString(
                'RewriteCond %{DOCUMENT_ROOT}/wp-content/webp-express/webp-images-bigger-than-source/uploads/%2%3.webp -f [OR]' . "\n" .
                '  RewriteCond ' . $biggerThanSourceDir . '/%2%3.webp -f',
                $rules
            );
        }

        public function testConverterRulesAreStillGenerated()
        {
            $config = self::baseConfig();
            $config['redirect-to-existing-in-htaccess'] = false;
            $config['enable-redirection-to-converter'] = true;

            $rules = HTAccessRules::generateHTAccessRulesFromConfigObj($config, 'uploads', true, true);

            $this->assertStringContainsString(
                'RewriteRule (?i).*$ /wp-content/plugins/webp-express/wod/webp-on-demand.php',
                $rules
            );
            $this->assertStringContainsString('E=WE_SOURCE_REL_HTACCESS:$0', $rules);
            $this->assertStringNotContainsString('Local Sites', $rules);
        }

        public function testNoRulesWhenNoImageTypes()
        {
            $config = self::baseConfig();
            $config['image-types'] = 0;

            $rules = HTAccessRules::generateHTAccessRulesFromConfigObj($config, 'uploads', true, true);

            $this->assertStringContainsString('WebP Express disabled', $rules);
        }
    }
}
