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
