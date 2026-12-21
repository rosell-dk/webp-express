<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\ImageRoot;
use WebPExpress\PathHelper;

/**
 * Characterization tests for how document-root quirks flow through the
 * path-handling helpers that feed the .htaccess generation and the image-roots
 * config.
 *
 * The setups simulated here mirror the reports grouped under "Paths, image
 * roots and sanity checks" in docs/triage/README.md: document roots with a
 * trailing slash (#654), WordPress in a subfolder (#305), a document root that
 * does not match the install (#584), a missing or unresolvable document root
 * (#299), symlinked document roots (#614 / #335) and Windows path separators
 * (#557).
 *
 * These tests pin the current behaviour, quirks included. A deliberate
 * behaviour change (for example relaxing the document-root requirement) should
 * consciously flip the affected assertions - the comments say which outcome is
 * a documented quirk rather than a desired property.
 */
class PathHelperDocRootTest extends TestCase
{
    private $root;
    private $previousDocumentRoot;

    protected function setUp(): void
    {
        $this->previousDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;

        $root = sys_get_temp_dir() . '/webp-express-docroot-' . uniqid();
        mkdir($root, 0777);
        // Native separator form, so prefix comparisons against realpath()
        // output behave like they do on a real server.
        $this->root = realpath($root);
    }

    protected function tearDown(): void
    {
        if ($this->previousDocumentRoot === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        }

        @rmdir($this->root);
    }

    // ------------------------------------------------------------------
    //  fixAbsPathToUseUnresolvedDocRoot: document root unavailable
    // ------------------------------------------------------------------

    public function testUnsetDocumentRootReturnsPathUnchanged()
    {
        unset($_SERVER['DOCUMENT_ROOT']);
        $uploads = $this->root . '/wp-content/uploads';

        $this->assertSame($uploads, PathHelper::fixAbsPathToUseUnresolvedDocRoot($uploads));
    }

    public function testEmptyDocumentRootReturnsPathUnchanged()
    {
        $_SERVER['DOCUMENT_ROOT'] = '';
        $uploads = $this->root . '/wp-content/uploads';

        $this->assertSame($uploads, PathHelper::fixAbsPathToUseUnresolvedDocRoot($uploads));
    }

    public function testUnresolvableDocumentRootReturnsPathUnchanged()
    {
        // open_basedir setups hit this branch too: realpath() returns false
        // when the document root cannot be resolved.
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/does-not-exist';
        $uploads = $this->root . '/wp-content/uploads';

        $this->assertSame($uploads, PathHelper::fixAbsPathToUseUnresolvedDocRoot($uploads));
    }

    public function testPathOutsideDocumentRootReturnsPathUnchanged()
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
        $elsewhere = dirname($this->root) . '/elsewhere/uploads';

        $this->assertSame($elsewhere, PathHelper::fixAbsPathToUseUnresolvedDocRoot($elsewhere));
    }

    // ------------------------------------------------------------------
    //  fixAbsPathToUseUnresolvedDocRoot: joining quirks
    // ------------------------------------------------------------------

    public function testDoubleTrailingSlashInDocumentRootJoinsWithOneSlash()
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '//';
        $uploads = $this->root . '/wp-content/uploads';

        $this->assertSame($uploads, PathHelper::fixAbsPathToUseUnresolvedDocRoot($uploads));
    }

    public function testExactDocumentRootWithoutTrailingSlashIsReturnedUnchanged()
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root;

        $this->assertSame($this->root, PathHelper::fixAbsPathToUseUnresolvedDocRoot($this->root));
    }

    /**
     * Documents a pre-existing quirk (not introduced by the #654 fix): the
     * prefix match is a plain strpos(), with no path-separator boundary
     * check. A directory whose name merely *starts* with the resolved
     * document root gets the unresolved spelling substituted into it.
     *
     * The callers only pass image-root dirs, which really are below the
     * document root, so this does not bite in practice. Flip the expectation
     * if a boundary check is ever added.
     */
    public function testNaivePrefixMatchAlsoSubstitutesIntoSiblingDirectory()
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('This symlink fixture requires a Unix-like filesystem.');
        }

        $alias = $this->root . '-alias';
        if (!@symlink($this->root, $alias)) {
            $this->markTestSkipped('Cannot create a document root symlink.');
        }

        try {
            $_SERVER['DOCUMENT_ROOT'] = $alias;
            $sibling = $this->root . '-extra/wp-content/uploads';

            $this->assertSame(
                $alias . '-extra/wp-content/uploads',
                PathHelper::fixAbsPathToUseUnresolvedDocRoot($sibling)
            );
        } finally {
            unlink($alias);
        }
    }

    /**
     * Documents a known gap in the #654 fix: the join only untrails forward
     * slashes. On Windows, when DOCUMENT_ROOT and the path both use
     * backslashes, a trailing backslash still produces a doubled separator -
     * the same failure class as #654, pre-existing on both old and new code.
     *
     * Update this expectation when the join learns about DIRECTORY_SEPARATOR.
     */
    public function testWindowsBackslashDocumentRootStillDoublesTheBackslash()
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows path separator behaviour.');
        }

        $_SERVER['DOCUMENT_ROOT'] = $this->root . '\\';
        $uploads = $this->root . '\\wp-content\\uploads';

        $this->assertSame(
            $this->root . '\\\\wp-content\\uploads',
            PathHelper::fixAbsPathToUseUnresolvedDocRoot($uploads)
        );
    }

    // ------------------------------------------------------------------
    //  getRelPathFromDocRootToDirNoDirectoryTraversalAllowed
    // ------------------------------------------------------------------

    public function testRelPathUnaffectedByTrailingSlashInDocumentRoot()
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/';
        $uploads = $this->root . '/wp-content/uploads';

        $this->assertSame(
            'wp-content/uploads',
            PathHelper::getRelPathFromDocRootToDirNoDirectoryTraversalAllowed($uploads)
        );
    }

    public function testRelPathToSubfolderInstallIncludesTheSubfolder()
    {
        // WordPress installed in a subfolder of the document root (#305).
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
        $subfolderUploads = $this->root . '/wordpress/wp-content/uploads';

        $this->assertSame(
            'wordpress/wp-content/uploads',
            PathHelper::getRelPathFromDocRootToDirNoDirectoryTraversalAllowed($subfolderUploads)
        );
    }

    /**
     * Pins the failure behind the #584 / #344 reports: when the document root
     * points somewhere else than the install, no relative path can be
     * calculated and an exception is thrown. The callers treat that as "cannot
     * use document root" and fall back to image roots - see
     * Paths::canUseDocRootForRelPaths().
     */
    public function testRelPathThrowsWhenDirIsOutsideDocumentRoot()
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
        $elsewhere = dirname($this->root) . '/other-place/uploads';

        $this->expectException('Exception');
        $this->expectExceptionMessage('dir is not below document root');
        PathHelper::getRelPathFromDocRootToDirNoDirectoryTraversalAllowed($elsewhere);
    }

    public function testRelPathThrowsWhenDocumentRootIsUnset()
    {
        unset($_SERVER['DOCUMENT_ROOT']);

        $this->expectException('Exception');
        $this->expectExceptionMessage('document root is not available');
        PathHelper::getRelPathFromDocRootToDirNoDirectoryTraversalAllowed($this->root . '/wp-content/uploads');
    }

    // ------------------------------------------------------------------
    //  ImageRoot::getAbsPath - the runtime counterpart that re-joins the
    //  document root with a "rel-path" image root definition (wod options)
    // ------------------------------------------------------------------

    public function testImageRootRelPathUnaffectedByTrailingSlashInDocumentRoot()
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/';
        $imageRoot = new ImageRoot(['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'x']);

        $this->assertSame($this->root . '/wp-content/uploads', $imageRoot->getAbsPath());
    }

    public function testImageRootUsesAbsPathWhenDocumentRootIsUnset()
    {
        unset($_SERVER['DOCUMENT_ROOT']);
        $uploads = $this->root . '/wp-content/uploads';
        $imageRoot = new ImageRoot(['id' => 'uploads', 'abs-path' => $uploads, 'url' => 'x']);

        $this->assertSame($uploads, $imageRoot->getAbsPath());
    }

    public function testImageRootThrowsOnRelPathWhenDocumentRootIsUnset()
    {
        unset($_SERVER['DOCUMENT_ROOT']);
        $imageRoot = new ImageRoot(['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'x']);

        $this->expectException('Exception');
        $this->expectExceptionMessage('DOCUMENT_ROOT is unavailable');
        $imageRoot->getAbsPath();
    }
}
