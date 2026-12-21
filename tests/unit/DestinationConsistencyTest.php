<?php

use PHPUnit\Framework\TestCase;
use WebPExpress\ConvertHelperIndependent;
use WebPExpress\Destination;
use WebPExpress\DestinationOptions;
use WebPExpress\ImageRoots;

/**
 * Two implementations calculate where a converted file goes:
 *
 * - ConvertHelperIndependent::getDestination() is used by Bulk Convert and
 *   by Convert when actually writing the file.
 * - Destination::getDestinationPathCorrespondingToSource() (through
 *   Paths::getDestinationPathCorrespondingToSource()) is used by the File
 *   Manager API.
 *
 * They duplicate a lot of subtle logic (mingled vs separate, extension append
 * vs set, doc-root vs image-roots). If they disagree, Bulk Convert keeps
 * listing files that are already converted, which is one of the reported
 * "it starts over every time" bugs.
 *
 * The matrix below checks that both return the same path for each combination.
 *
 * @covers \WebPExpress\ConvertHelperIndependent
 * @covers \WebPExpress\Destination
 */
class DestinationConsistencyTest extends TestCase
{
    private $base;
    private $site;
    private $content;
    private $uploads;
    private $themes;
    private $cache;
    private $imageRoots;
    private $origDocRoot;

    protected function setUp(): void
    {
        $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $this->base = $tmp . '/webpexpress-dest-' . bin2hex(random_bytes(4));

        $this->site = $this->base . '/site';
        $this->content = $this->site . '/wp-content';
        $this->uploads = $this->content . '/uploads';
        $this->themes = $this->content . '/themes';
        $this->cache = $this->content . '/webp-express';

        mkdir($this->uploads . '/2024/01', 0777, true);
        mkdir($this->themes . '/mytheme', 0777, true);
        mkdir($this->cache, 0777, true);
        file_put_contents($this->uploads . '/2024/01/photo.jpg', 'x');
        file_put_contents($this->themes . '/mytheme/style.png', 'x');

        $this->imageRoots = new ImageRoots([
            ['id' => 'uploads', 'url' => 'http://example.com/wp-content/uploads', 'abs-path' => $this->uploads],
            ['id' => 'themes', 'url' => 'http://example.com/wp-content/themes', 'abs-path' => $this->themes],
            ['id' => 'wp-content', 'url' => 'http://example.com/wp-content', 'abs-path' => $this->content],
            ['id' => 'index', 'url' => 'http://example.com', 'abs-path' => $this->site],
        ]);

        $this->origDocRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;
        $_SERVER['DOCUMENT_ROOT'] = $this->site;
    }

    protected function tearDown(): void
    {
        if ($this->origDocRoot === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->origDocRoot;
        }
        $this->removeDir($this->base);
    }

    private function removeDir($dir)
    {
        if (!file_exists($dir)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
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

    public function destinationProvider()
    {
        $sources = [
            'uploads' => '/uploads/2024/01/photo.jpg',
            'themes' => '/themes/mytheme/style.png',
        ];
        $cases = [];
        foreach (['mingled', 'separate'] as $folder) {
            foreach (['append', 'set'] as $ext) {
                foreach ([false, true] as $useDocRoot) {
                    foreach ($sources as $sourceName => $suffix) {
                        $label = $folder . ' / ' . $ext . ' / ' .
                            ($useDocRoot ? 'doc-root' : 'image-roots') . ' / ' . $sourceName;
                        $cases[$label] = [$folder, $ext, $useDocRoot, $suffix];
                    }
                }
            }
        }
        return $cases;
    }

    /**
     * @dataProvider destinationProvider
     */
    public function testBothImplementationsAgree($folder, $ext, $useDocRoot, $suffix)
    {
        if (strpos($suffix, '/uploads/') === 0) {
            $source = $this->uploads . substr($suffix, strlen('/uploads'));
        } else {
            $source = $this->themes . substr($suffix, strlen('/themes'));
        }

        $fromConvertHelper = ConvertHelperIndependent::getDestination(
            $source,
            $folder,
            $ext,
            $this->cache,
            $this->uploads,
            $useDocRoot,
            $this->imageRoots
        );

        $fromDestination = Destination::getDestinationPathCorrespondingToSource(
            $source,
            $this->cache,
            $this->uploads,
            new DestinationOptions($folder == 'mingled', $useDocRoot, $ext == 'set', 'uploads'),
            $this->imageRoots
        );

        $this->assertNotFalse($fromConvertHelper);
        $this->assertSame($fromConvertHelper, $fromDestination);
    }

    /**
     * A document root ending in a slash (#654) must not leak into the
     * destination paths. The doc-root structure resolves the document root
     * with realpath() (which never returns a trailing slash) and the
     * image-roots structure re-joins it through ImageRoot::getAbsPath(),
     * which untrails it first.
     */
    public function testDocumentRootTrailingSlashDoesNotChangeDestinations()
    {
        $source = $this->uploads . '/2024/01/photo.jpg';

        $docRootResults = [];
        $imageRootResults = [];
        foreach ([false, true] as $trailingSlash) {
            $_SERVER['DOCUMENT_ROOT'] = $this->site . ($trailingSlash ? '/' : '');

            $docRootResults[] = ConvertHelperIndependent::getDestination(
                $source,
                'separate',
                'append',
                $this->cache,
                $this->uploads,
                true,
                $this->imageRoots
            );

            $imageRootResults[] = Destination::getDestinationPathCorrespondingToSource(
                $source,
                $this->cache,
                $this->uploads,
                new DestinationOptions(false, false, false, 'uploads'),
                new ImageRoots([
                    ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
                ])
            );
        }

        $this->assertSame($docRootResults[0], $docRootResults[1]);
        $this->assertSame(
            $this->cache . '/webp-images/doc-root/wp-content/uploads/2024/01/photo.jpg.webp',
            str_replace('\\', '/', $docRootResults[0])
        );

        $this->assertSame($imageRootResults[0], $imageRootResults[1]);
        $this->assertSame(
            $this->cache . '/webp-images/uploads/2024/01/photo.jpg.webp',
            str_replace('\\', '/', $imageRootResults[0])
        );
    }

    /**
     * On multisite, wp_upload_dir() returns ".../uploads/sites/<id>" for the
     * current subsite, so the "uploads" image root itself ends with
     * sites/<id>. The conversion pipeline mirrors the source relative to
     * that root, so sites/<id> is not part of the cache path - while
     * Paths::destinationRoot() appends sites/<id> to the destination root
     * (#510). That disagreement is reported as #612. These assertions pin
     * the conversion-side convention; reconciling the two is the #612 work.
     */
    public function testSubsiteUploadsRootStripsSitesSegmentFromDestination()
    {
        $subsiteUploads = $this->uploads . '/sites/4';
        mkdir($subsiteUploads . '/2024/01', 0777, true);
        $source = $subsiteUploads . '/2024/01/photo.jpg';
        file_put_contents($source, 'x');

        $imageRoots = new ImageRoots([
            ['id' => 'uploads', 'url' => 'http://example.com/wp-content/uploads/sites/4', 'abs-path' => $subsiteUploads],
        ]);

        $fromConvertHelper = ConvertHelperIndependent::getDestination(
            $source,
            'separate',
            'append',
            $this->cache,
            $subsiteUploads,
            false,
            $imageRoots
        );
        $fromDestination = Destination::getDestinationPathCorrespondingToSource(
            $source,
            $this->cache,
            $subsiteUploads,
            new DestinationOptions(false, false, false, 'uploads'),
            $imageRoots
        );

        $this->assertNotFalse($fromConvertHelper);
        $this->assertSame($fromConvertHelper, $fromDestination);
        $this->assertSame(
            $this->cache . '/webp-images/uploads/2024/01/photo.jpg.webp',
            str_replace('\\', '/', $fromConvertHelper)
        );

        // In the doc-root structure the sites/<id> part IS kept, because the
        // whole path relative to the document root is mirrored.
        $fromConvertHelperDocRoot = ConvertHelperIndependent::getDestination(
            $source,
            'separate',
            'append',
            $this->cache,
            $subsiteUploads,
            true,
            $imageRoots
        );

        $this->assertSame(
            $this->cache . '/webp-images/doc-root/wp-content/uploads/sites/4/2024/01/photo.jpg.webp',
            str_replace('\\', '/', $fromConvertHelperDocRoot)
        );
    }
}
