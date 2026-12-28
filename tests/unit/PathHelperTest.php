<?php

use PHPUnit\Framework\TestCase;
use WebPExpress\PathHelper;

class PathHelperTest extends TestCase
{
    private $root;
    private $previousDocumentRoot;

    protected function setUp(): void
    {
        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;

        $root = sys_get_temp_dir() . '/webp-express-doc-root-' . uniqid();
        mkdir($root);
        $this->root = realpath($root);
    }

    protected function tearDown(): void
    {
        if ($this->previousDocumentRoot === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        }

        rmdir($this->root);
    }

    /**
     * @dataProvider trailingSlashProvider
     */
    public function testJoinsDocumentRootAndDescendantWithOneSlash($trailingSlash)
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root . $trailingSlash;
        $uploads = $this->root . '/wp-content/uploads';

        $this->assertSame($uploads, PathHelper::fixAbsPathToUseUnresolvedDocRoot($uploads));
    }

    public function trailingSlashProvider()
    {
        return [
            'without trailing slash' => [''],
            'with trailing slash' => ['/'],
        ];
    }

    /**
     * The path equals the resolved document root. The unresolved spelling
     * is returned without a trailing slash: the callers append their own
     * separator, so keeping DOCUMENT_ROOT's trailing slash would double
     * it (the "index" .htaccess anchors its regex on the document root
     * itself).
     */
    public function testExactRootIsReturnedWithoutTrailingSlash()
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/';

        $this->assertSame($this->root, PathHelper::fixAbsPathToUseUnresolvedDocRoot($this->root));
    }

    public function testKeepsUnresolvedSymlinkInDescendantPath()
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('This symlink fixture requires a Unix-like filesystem.');
        }

        $alias = $this->root . '-linked';
        if (!@symlink($this->root, $alias)) {
            $this->markTestSkipped('Cannot create a document root symlink.');
        }

        try {
            $_SERVER['DOCUMENT_ROOT'] = $alias . '/';

            $this->assertSame(
                $alias . '/wp-content/uploads',
                PathHelper::fixAbsPathToUseUnresolvedDocRoot($this->root . '/wp-content/uploads')
            );
        } finally {
            unlink($alias);
        }
    }

    public function testFilesystemRootKeepsLeadingSlash()
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('This fixture uses a Unix filesystem root.');
        }

        $_SERVER['DOCUMENT_ROOT'] = '/';

        $this->assertSame('/', PathHelper::fixAbsPathToUseUnresolvedDocRoot('/'));
        $this->assertSame($this->root, PathHelper::fixAbsPathToUseUnresolvedDocRoot($this->root));
    }

    // ---- path membership with Windows separators (#557) ----

    /**
     * #557: isPathWithinExistingDirPath() compared with literal '/'
     * suffixes, so a backslash path under a forward-slash dir (the normal
     * XAMPP shape: realpath() output next to WP constants) never matched.
     * The reporter's example, verbatim in shape. String logic only - the
     * paths do not exist, and the test runs on any OS.
     */
    public function testIsPathWithinExistingDirPathWithMixedSeparators()
    {
        $this->assertTrue(PathHelper::isPathWithinExistingDirPath(
            'C:\\xampp\\htdocs\\wp\\wp-content\\plugins\\webp-express/test/alphatest.png',
            'C:\\xampp\\htdocs\\wp/wp-content/plugins'
        ));
        // and the mirror image: forward-slash path, backslash dir
        $this->assertTrue(PathHelper::isPathWithinExistingDirPath(
            'C:/xampp/htdocs/wp/wp-content/plugins/webp-express/test/alphatest.png',
            'C:\\xampp\\htdocs\\wp\\wp-content\\plugins'
        ));
        // a sibling dir sharing the prefix is still not within, in either spelling
        $this->assertFalse(PathHelper::isPathWithinExistingDirPath(
            'C:\\xampp\\htdocs\\wp\\wp-content\\uploads-private\\secret.jpg',
            'C:\\xampp\\htdocs\\wp/wp-content/uploads'
        ));
        $this->assertFalse(PathHelper::isPathWithinExistingDirPath(
            'C:/xampp/htdocs/wp/wp-content/uploads-private/secret.jpg',
            'C:\\xampp\\htdocs\\wp\\wp-content\\uploads'
        ));
    }

    public function testIsFilePathWithinDirPathWithMixedSeparators()
    {
        $this->assertTrue(PathHelper::isFilePathWithinDirPath(
            'C:\\xampp\\htdocs\\wp\\wp-content\\uploads\\2026\\01\\photo.jpg',
            'C:/xampp/htdocs/wp/wp-content/uploads'
        ));
        $this->assertFalse(PathHelper::isFilePathWithinDirPath(
            'C:\\xampp\\htdocs\\wp\\wp-content\\uploads-private\\secret.jpg',
            'C:/xampp/htdocs/wp/wp-content/uploads'
        ));
    }

    public function testIsAbsPathRecognisesWindowsPaths()
    {
        $this->assertTrue(PathHelper::isAbsPath('/var/www/html/index.php'));
        $this->assertTrue(PathHelper::isAbsPath('\\xampp\\htdocs\\wp\\index.php'));
        $this->assertTrue(PathHelper::isAbsPath('C:\\xampp\\htdocs\\wp\\index.php'));
        $this->assertTrue(PathHelper::isAbsPath('C:/xampp/htdocs/wp/index.php'));
        $this->assertTrue(PathHelper::isAbsPath('\\\\server\\share\\index.php'));
        $this->assertFalse(PathHelper::isAbsPath('wp-content/uploads/photo.jpg'));
        $this->assertFalse(PathHelper::isAbsPath('C:relative\\photo.jpg'));
    }

    /**
     * The boundary-aware prefix test behind the destination root loops
     * (phase 5): a sibling dir sharing the root's prefix must not match,
     * and mixed separators must not defeat the match.
     */
    public function testIsPathBelowResolvedDirRequiresSeparatorBoundary()
    {
        $this->assertTrue(PathHelper::isPathBelowResolvedDir('/var/www/uploads/2026/photo.jpg', '/var/www/uploads'));
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('/var/www/uploads-private/photo.jpg', '/var/www/uploads'));
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('/var/www/uploads', '/var/www/uploads'));
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('/var/www', '/var/www/uploads'));
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('/var/www/uploads2/photo.jpg', '/var/www/uploads'));
        // filesystem root: everything is below it, but it is not below itself
        $this->assertTrue(PathHelper::isPathBelowResolvedDir('/photo.jpg', '/'));
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('/', '/'));
        // Windows spellings, mixed
        $this->assertTrue(PathHelper::isPathBelowResolvedDir('C:\\site\\uploads\\photo.jpg', 'C:/site/uploads'));
        $this->assertTrue(PathHelper::isPathBelowResolvedDir('C:\\photo.jpg', 'C:\\'));
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('C:\\site\\uploads-private\\photo.jpg', 'C:\\site\\uploads'));
        // unresolvable dir (realpath() failure) never matches
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('/var/www/uploads/photo.jpg', false));
        $this->assertFalse(PathHelper::isPathBelowResolvedDir('/var/www/uploads/photo.jpg', ''));
    }

    // ---- guessWebPExpressContentDir ----

    public function testGuessContentDirFindsItWhenTheFolderIsThere()
    {
        // normal layout: [wp-content]/plugins/webp-express
        $wpContent = $this->root . '/the-content';
        $pluginDir = $wpContent . '/plugins/webp-express';
        mkdir($wpContent . '/webp-express', 0777, true);
        mkdir($pluginDir, 0777, true);

        try {
            $this->assertSame(
                $wpContent . '/webp-express',
                PathHelper::guessWebPExpressContentDir($pluginDir)
            );
        } finally {
            rmdir($pluginDir);
            rmdir($wpContent . '/plugins');
            rmdir($wpContent . '/webp-express');
            rmdir($wpContent);
        }
    }

    public function testGuessContentDirAbandonsWhenTheFolderIsNotThere()
    {
        // e.g. the plugin dir was configured to live outside wp-content.
        // Nothing must be returned - writing two levels up would risk
        // landing in a folder that should not be written to (#659).
        $pluginDir = $this->root . '/plugins/webp-express';
        mkdir($pluginDir, 0777, true);

        try {
            $this->assertNull(PathHelper::guessWebPExpressContentDir($pluginDir));
        } finally {
            rmdir($pluginDir);
            rmdir($this->root . '/plugins');
        }
    }
}
