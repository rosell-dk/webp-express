<?php

use PHPUnit\Framework\TestCase;
use WebPExpress\SanityCheck;
use WebPExpress\SanityException;

/**
 * Tests for SanityCheck::absFileInOneOfTheseRoots()
 *
 * Every test gets a fresh fixture in the system temp dir:
 *
 *   <base>/site/                            "index" root
 *   <base>/site/root.jpg
 *   <base>/site/wp-content/                 "wp-content" root
 *   <base>/site/wp-content/other/c.jpg
 *   <base>/site/wp-content/uploads/         "uploads" root (a.jpg, 2026/12/b.png, "with space.jpg", a+b.jpg)
 *   <base>/site/wp-content/uploads-private/secret.jpg   (sibling sharing the "uploads" prefix)
 *   <base>/site/wp-content/themes/mytheme/theme.jpg     "themes" root
 *   <base>/site/wp-content/plugins/myplugin/plugin.png  "plugins" root
 *   <base>/outside/secret.jpg               not inside any root
 *
 * All paths use forward slashes only (also on Windows), like the plugin code does.
 * Tests that need symlinks are skipped on Windows. Run them in Docker/WSL.
 */
class SanityCheckFileInRootsTest extends TestCase
{
    private $base;
    private $site;
    private $content;
    private $uploads;
    private $themes;
    private $plugins;
    private $outside;
    private $origErrorLog;

    protected function setUp(): void
    {
        $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $this->base = $tmp . '/webpexpress-roots-' . bin2hex(random_bytes(4));

        $this->site    = $this->base . '/site';
        $this->content = $this->site . '/wp-content';
        $this->uploads = $this->content . '/uploads';
        $this->themes  = $this->content . '/themes';
        $this->plugins = $this->content . '/plugins';
        $this->outside = $this->base . '/outside';

        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/2026/12/b.png');
        $this->createFile($this->uploads . '/with space.jpg');
        $this->createFile($this->uploads . '/a+b.jpg');
        $this->createFile($this->content . '/uploads-private/secret.jpg');
        $this->createFile($this->themes . '/mytheme/theme.jpg');
        $this->createFile($this->plugins . '/myplugin/plugin.png');
        $this->createFile($this->content . '/other/c.jpg');
        $this->createFile($this->site . '/root.jpg');
        $this->createFile($this->outside . '/secret.jpg');

        // SanityCheck::fail() calls error_log(). Keep that out of the test output.
        $this->origErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->base . '/php-error.log');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->origErrorLog);
        $this->removeTree($this->base);
    }

    // ------------------------------------------------------------------
    //  Accepted
    // ------------------------------------------------------------------

    public function testAcceptsFileInsideRootAndReturnsInput()
    {
        $file = $this->uploads . '/a.jpg';
        $this->assertSame($file, SanityCheck::absFileInOneOfTheseRoots($file, $this->allRoots()));
    }

    public function testAcceptsFileInNestedSubdir()
    {
        $this->assertAccepted($this->uploads . '/2026/12/b.png', [$this->uploads]);
    }

    public function testAcceptsFilenamesWithSpaceAndPlus()
    {
        $this->assertAccepted($this->uploads . '/with space.jpg', [$this->uploads]);
        $this->assertAccepted($this->uploads . '/a+b.jpg', [$this->uploads]);
    }

    public function testAcceptsFileInLaterRoot()
    {
        $this->assertAccepted($this->themes . '/mytheme/theme.jpg', [$this->uploads, $this->themes]);
        $this->assertAccepted($this->plugins . '/myplugin/plugin.png', $this->allRoots());
    }

    public function testRootsAreRespected()
    {
        $file = $this->site . '/root.jpg';

        // only inside the "index" root
        $this->assertRejected($file, [$this->uploads, $this->themes, $this->plugins]);
        $this->assertAccepted($file, $this->allRoots());
    }

    public function testAcceptsRootWithTrailingSlash()
    {
        $this->assertAccepted($this->uploads . '/a.jpg', [$this->uploads . '/']);
    }

    public function testAcceptsRootSpelledWithDotSegment()
    {
        // image-roots stores the index root as rel-path ".", which may end up as ".../site/."
        $this->assertAccepted($this->uploads . '/a.jpg', [$this->site . '/.']);
    }

    public function testSkipsMissingRootAndStillMatchesLaterRoot()
    {
        // A missing root cannot contain an existing file; it is skipped and
        // later roots can still match.
        $this->assertAccepted(
            $this->uploads . '/a.jpg',
            [$this->base . '/does-not-exist', $this->uploads]
        );
    }

    // ------------------------------------------------------------------
    //  filePathWithinOneOfTheseRoots (paths that need not exist)
    // ------------------------------------------------------------------

    /**
     * The destination of a conversion does not exist yet - the check must
     * accept it beneath a root (#656 phase 1).
     */
    public function testPathVariantAcceptsNonExistingPathBeneathRoot()
    {
        $dest = $this->uploads . '/2026/does-not-exist-yet.jpg.webp';
        $this->assertSame($dest, SanityCheck::filePathWithinOneOfTheseRoots($dest, [$this->uploads]));
    }

    public function testPathVariantAcceptsPathBeneathRootThatDoesNotExistYet()
    {
        // A fresh install may not have created the cache root yet; the
        // lexical containment must still work (#656 phase 1).
        $cacheRoot = $this->base . '/cache-root-not-created-yet';
        $dest = $cacheRoot . '/doc-root/wp-content/uploads/a.jpg.webp';

        $this->assertSame($dest, SanityCheck::filePathWithinOneOfTheseRoots($dest, [$cacheRoot]));
    }

    public function testPathVariantRejectsPathOutsideRoots()
    {
        $this->expectException(SanityException::class);
        $this->expectExceptionMessage('outside allowed roots');

        SanityCheck::filePathWithinOneOfTheseRoots(
            $this->outside . '/secret.jpg.webp',
            [$this->uploads]
        );
    }

    public function testPathVariantIgnoresInvalidRootEntries()
    {
        $dest = $this->uploads . '/a.jpg.webp';
        $this->assertSame(
            $dest,
            SanityCheck::filePathWithinOneOfTheseRoots($dest, [null, '', false, 42, [], $this->uploads])
        );
    }

    public function testIgnoresInvalidRootEntries()
    {
        $this->assertAccepted(
            $this->uploads . '/a.jpg',
            [null, '', false, 42, [], $this->uploads]
        );
    }

    // ------------------------------------------------------------------
    //  Rejected: location
    // ------------------------------------------------------------------

    public function testRejectsFileOutsideAllRoots()
    {
        $this->assertRejected($this->outside . '/secret.jpg', $this->allRoots());
    }

    public function testRejectsSiblingDirSharingPrefixWithRoot()
    {
        $this->assertRejected($this->content . '/uploads-private/secret.jpg', [$this->uploads]);
        $this->assertRejected($this->content . '/uploads-private/secret.jpg', [$this->uploads . '/']);
    }

    public function testRejectsWhenNoRootsAreGiven()
    {
        $this->assertRejected($this->uploads . '/a.jpg', []);
    }

    public function testRejectsWhenAllRootsAreMissing()
    {
        $this->assertRejected($this->uploads . '/a.jpg', [$this->base . '/nope', $this->base . '/nope2']);
    }

    public function testSlashIsNeverAccepted()
    {
        $this->assertRejected($this->uploads . '/a.jpg', ['/']);
        $this->assertAccepted($this->uploads . '/a.jpg', ['/', $this->uploads]);
    }

    // ------------------------------------------------------------------
    //  Rejected: not an existing regular file
    // ------------------------------------------------------------------

    public function testRejectsFileThatDoesNotExist()
    {
        $this->assertRejected($this->uploads . '/missing.jpg', $this->allRoots());
    }

    public function testRejectsDirectory()
    {
        $this->assertRejected($this->uploads . '/2026', $this->allRoots());
        $this->assertRejected($this->uploads, $this->allRoots());
    }

    public function testErrorMessageIsTheSameForMissingAndOutsideRoots()
    {
        $missing = $this->assertRejected($this->uploads . '/missing.jpg', $this->allRoots());
        $outside = $this->assertRejected($this->outside . '/secret.jpg', $this->allRoots());
        $this->assertSame($missing->getMessage(), $outside->getMessage());
    }

    // ------------------------------------------------------------------
    //  Rejected: malformed input
    // ------------------------------------------------------------------

    public static function malformedSuffixProvider()
    {
        return [
            'NUL at the end'              => ["/a.jpg\0"],
            'NUL in the middle'           => ["/a.jpg\0.png"],
            'newline'                     => ["/a.jpg\n"],
            'tab'                         => ["/a\t.jpg"],
            // Starts with the root and the target exists, so only the "../" check stops it
            'traversal out of the root'   => ['/../../../outside/secret.jpg'],
            // Harmless, but legitimate requests never contain "../", so it is rejected too
            'traversal staying inside'    => ['/2026/../a.jpg'],
            'traversal deeper down'       => ['/2026/12/../../a.jpg'],
        ];
    }

    /**
     * @dataProvider malformedSuffixProvider
     */
    public function testRejectsMalformedPathsInsideRoot($suffix)
    {
        $this->assertRejected($this->uploads . $suffix, $this->allRoots());
    }

    public static function notAbsoluteOrWrapperProvider()
    {
        return [
            'empty string'    => [''],
            'bare filename'   => ['a.jpg'],
            'relative path'   => ['wp-content/uploads/a.jpg'],
            'phar wrapper'    => ['phar:///some/archive.phar/a.jpg'],
            'php filter'      => ['php://filter/resource=/etc/passwd'],
            'file wrapper'    => ['file:///etc/passwd'],
            'data wrapper'    => ['data://text/plain;base64,AAAA'],
            'dotted wrapper'  => ['compress.zlib:///etc/passwd'],
        ];
    }

    /**
     * @dataProvider notAbsoluteOrWrapperProvider
     */
    public function testRejectsNotAbsoluteAndStreamWrapperPaths($input)
    {
        $this->assertRejected($input, $this->allRoots());
    }

    public function testRejectsEncodedTraversalOnceDecoded()
    {
        $encoded = $this->uploads . '/%2e%2e%2f%2e%2e%2f%2e%2e%2foutside/secret.jpg';

        // Not decoded by the method: it is just a file name that does not exist
        $this->assertRejected($encoded, $this->allRoots());

        // The caller decodes first (WebPOnDemand does). Now the "../" is real, and must be caught
        $this->assertRejected(urldecode($encoded), $this->allRoots());
    }

    // ------------------------------------------------------------------
    //  Symlinks (Unix only)
    // ------------------------------------------------------------------

    public function testSymlinkedRootAcceptsBothSpellings()
    {
        $real = $this->base . '/real-uploads';
        $link = $this->base . '/link-uploads';
        $this->createFile($real . '/c.jpg');
        $this->makeSymlink($real, $link);

        $this->assertAccepted($link . '/c.jpg', [$link]);   // symlink spelling, root = symlink
        $this->assertAccepted($real . '/c.jpg', [$link]);   // resolved spelling, root = symlink
        $this->assertAccepted($link . '/c.jpg', [$real]);   // symlink spelling, root = resolved
    }

    public function testSymlinkedRootDoesNotAcceptFilesElsewhere()
    {
        $real = $this->base . '/real-uploads';
        $link = $this->base . '/link-uploads';
        $this->createFile($real . '/c.jpg');
        $this->makeSymlink($real, $link);

        $this->assertRejected($this->outside . '/secret.jpg', [$link]);
        $this->assertRejected($this->uploads . '/a.jpg', [$link]);
    }

    public function testSymlinkedDocumentRootAcceptsBothSpellings()
    {
        $current = $this->base . '/current';
        $this->makeSymlink($this->site, $current);

        $this->assertAccepted($this->uploads . '/a.jpg', [$current]);
        $this->assertAccepted($current . '/wp-content/uploads/a.jpg', [$this->site]);
    }

    public function testSymlinkInsideRootPointingOutsideIsAcceptedByDesign()
    {
        // Documents CURRENT behaviour: the lexical match accepts it. Nobody but the site owner can
        // create such a link. Flip to assertRejected() if you decide to tighten this.
        $this->makeSymlink($this->outside . '/secret.jpg', $this->uploads . '/escape.jpg');

        $this->assertAccepted($this->uploads . '/escape.jpg', [$this->uploads]);
    }

    // ------------------------------------------------------------------
    //  Helpers
    // ------------------------------------------------------------------

    /** Same order as image-roots in wod-options: uploads, themes, plugins, wp-content, index */
    private function allRoots()
    {
        return [$this->uploads, $this->themes, $this->plugins, $this->content, $this->site];
    }

    private function assertAccepted($file, $roots)
    {
        $this->assertSame($file, SanityCheck::absFileInOneOfTheseRoots($file, $roots), $file);
    }

    /** @return SanityException */
    private function assertRejected($input, $roots)
    {
        try {
            SanityCheck::absFileInOneOfTheseRoots($input, $roots);
        } catch (SanityException $e) {
            $this->addToAssertionCount(1);
            return $e;
        }
        $this->fail('Expected SanityException for: ' . json_encode($input));
    }

    private function createFile($path)
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, 'x');
    }

    private function makeSymlink($target, $link)
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Symlink tests are Unix-only. Run them in Docker/WSL.');
        }
        if (!@symlink($target, $link)) {
            $this->markTestSkipped('Could not create symlink: ' . $link);
        }
    }

    private function removeTree($path)
    {
        if (is_link($path) || is_file($path)) {
            if (!@unlink($path)) {
                @rmdir($path);
            }
            return;
        }
        if (is_dir($path)) {
            $items = scandir($path);
            if ($items !== false) {
                foreach ($items as $item) {
                    if ($item === '.' || $item === '..') {
                        continue;
                    }
                    $this->removeTree($path . '/' . $item);
                }
            }
            @rmdir($path);
        }
    }
}