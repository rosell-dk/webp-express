<?php

use PHPUnit\Framework\TestCase;
use WebPExpress\BulkConvertScanner;
use WebPExpress\ImageRoots;

/**
 * Tests for the paginated scanner behind Bulk Convert.
 *
 * The scanner must return every file exactly once across batches, no matter
 * where the batch boundaries fall, and it must keep its cursor small and
 * resumable. Fixtures live in the system temp dir, like BulkConvertListTest.
 *
 * @covers \WebPExpress\BulkConvertScanner
 */
class BulkConvertScannerTest extends TestCase
{
    private $base;
    private $uploads;
    private $themes;
    private $cache;

    protected function setUp(): void
    {
        $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $this->base = $tmp . '/webpexpress-scan-' . bin2hex(random_bytes(4));
        $this->uploads = $this->base . '/uploads';
        $this->themes = $this->base . '/themes';
        $this->cache = $this->base . '/webp-express';

        mkdir($this->uploads . '/2024/01', 0777, true);
        mkdir($this->themes . '/my-theme', 0777, true);
        mkdir($this->cache, 0777, true);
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

    private function createFile($path)
    {
        if (!file_exists(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'x');
    }

    private function listOptions($overrides = [])
    {
        $options = [
            'ext' => 'append',
            'destination-folder' => 'mingled',
            'webExpressContentDirAbs' => $this->cache,
            'uploadDirAbs' => $this->uploads,
            'useDocRootForStructuringCacheDir' => false,
            'imageRoots' => new ImageRoots([
                [
                    'id' => 'uploads',
                    'url' => 'http://example.com/wp-content/uploads',
                    'abs-path' => $this->uploads,
                ],
                [
                    'id' => 'themes',
                    'url' => 'http://example.com/wp-content/themes',
                    'abs-path' => $this->themes,
                ],
            ]),
            'filter' => [
                'only-converted' => false,
                'only-unconverted' => true,
                'image-types' => 3,
                'max-depth' => 100,
            ],
            'flattenList' => true,
        ];
        foreach ($overrides as $key => $value) {
            $options[$key] = $value;
        }
        return $options;
    }

    private function roots()
    {
        return [
            ['groupName' => 'uploads', 'root' => $this->uploads],
            ['groupName' => 'themes', 'root' => $this->themes],
        ];
    }

    /**
     * Run the scanner until it is done, with a hard safety cap.
     *
     * @return array ['files' => array, 'calls' => int]
     */
    private function scanAll($overrides = [], $maxFiles = 3, $maxEntries = 1000, $roots = null)
    {
        if (is_null($roots)) {
            $roots = $this->roots();
        }
        $options = $this->listOptions($overrides);
        $cursor = BulkConvertScanner::initialCursor();
        $files = [];
        $stats = ['images' => 0, 'converted' => 0, 'missing' => 0];
        $calls = 0;

        do {
            $result = BulkConvertScanner::scan($roots, $options, $cursor, $maxFiles, $maxEntries);
            $cursor = $result['cursor'];
            $files = array_merge($files, $result['files']);
            foreach (['images', 'converted', 'missing'] as $key) {
                $stats[$key] += $result['stats'][$key];
            }
            $calls++;
            if ($calls > 1000) {
                $this->fail('Scanner did not terminate');
            }
        } while (!$result['done']);

        return ['files' => $files, 'calls' => $calls, 'stats' => $stats];
    }

    private function relativePaths($files)
    {
        $paths = [];
        foreach ($files as $file) {
            $paths[] = $file['relative'];
        }
        sort($paths);
        return $paths;
    }

    public function testEveryFileIsScannedExactlyOnceAcrossBatches()
    {
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/b.png');
        $this->createFile($this->uploads . '/2024/01/c.jpg');
        $this->createFile($this->uploads . '/2024/02/d.png');
        $this->createFile($this->uploads . '/2025/e.jpg');
        $this->createFile($this->uploads . '/note.txt');

        $result = $this->scanAll([], 2, 1000);

        $this->assertSame(
            ['2024/01/c.jpg', '2024/02/d.png', '2025/e.jpg', 'a.jpg', 'b.png'],
            $this->relativePaths($result['files'])
        );
        $this->assertSame(['images' => 5, 'converted' => 0, 'missing' => 5], $result['stats']);
        $this->assertGreaterThan(1, $result['calls']);
    }

    public function testMultipleRootsKeepTheirGroupNames()
    {
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->themes . '/my-theme/b.png');

        $result = $this->scanAll([], 1, 1000);

        $byGroup = [];
        foreach ($result['files'] as $file) {
            $byGroup[$file['groupName']][] = $file['relative'];
        }
        $this->assertSame(['a.jpg'], $byGroup['uploads']);
        $this->assertSame(['my-theme/b.png'], $byGroup['themes']);
    }

    public function testAlreadyConvertedFilesAreSkipped()
    {
        $this->createFile($this->uploads . '/converted.jpg');
        $this->createFile($this->uploads . '/converted.jpg.webp');
        $this->createFile($this->uploads . '/pending.jpg');

        $result = $this->scanAll();

        $this->assertSame(['pending.jpg'], $this->relativePaths($result['files']));
        $this->assertSame(['images' => 2, 'converted' => 1, 'missing' => 1], $result['stats']);
    }

    public function testReconvertModeIncludesAlreadyConvertedFiles()
    {
        $this->createFile($this->uploads . '/converted.jpg');
        $this->createFile($this->uploads . '/converted.jpg.webp');
        $this->createFile($this->uploads . '/pending.jpg');

        $options = [
            'filter' => [
                'only-converted' => false,
                'only-unconverted' => false,
                'image-types' => 3,
                'max-depth' => 100,
            ],
        ];
        $result = $this->scanAll($options);

        $this->assertSame(['converted.jpg', 'pending.jpg'], $this->relativePaths($result['files']));
    }

    public function testImageTypeFilterAndCaseInsensitiveExtension()
    {
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/b.JPG');
        $this->createFile($this->uploads . '/c.png');
        $this->createFile($this->uploads . '/d.PNG');
        $this->createFile($this->uploads . '/e.txt');

        $options = [
            'filter' => [
                'only-converted' => false,
                'only-unconverted' => true,
                'image-types' => 1,
                'max-depth' => 100,
            ],
        ];
        $result = $this->scanAll($options);

        $this->assertSame(['a.jpg', 'b.JPG'], $this->relativePaths($result['files']));
    }

    public function testEntryBudgetSplitsWorkAndStillFindsEverything()
    {
        for ($i = 0; $i < 30; $i++) {
            $this->createFile($this->uploads . '/flat/note-' . $i . '.txt');
        }
        $this->createFile($this->uploads . '/flat/deep.jpg');

        $result = $this->scanAll([], 100, 5);

        $this->assertSame(['flat/deep.jpg'], $this->relativePaths($result['files']));
        $this->assertGreaterThan(1, $result['calls']);
    }

    public function testMaxDepthLimitsDescent()
    {
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/one/b.jpg');
        $this->createFile($this->uploads . '/one/two/c.jpg');

        $options = [
            'filter' => [
                'only-converted' => false,
                'only-unconverted' => true,
                'image-types' => 3,
                'max-depth' => 1,
            ],
        ];
        $result = $this->scanAll($options);

        $this->assertSame(['a.jpg', 'one/b.jpg'], $this->relativePaths($result['files']));
    }

    public function testMissingRootEndsScan()
    {
        $roots = [
            ['groupName' => 'uploads', 'root' => $this->base . '/does-not-exist'],
        ];

        $result = $this->scanAll([], 10, 100, $roots);

        $this->assertSame([], $result['files']);
    }

    public function testEmptyRootListIsDoneImmediately()
    {
        $options = $this->listOptions();
        $result = BulkConvertScanner::scan([], $options, BulkConvertScanner::initialCursor());

        $this->assertTrue($result['done']);
        $this->assertSame([], $result['files']);
    }

    public function testCursorCannotEscapeTheRoot()
    {
        $this->createFile($this->uploads . '/inside.jpg');

        $options = $this->listOptions();
        $cursor = [
            'rootIndex' => 0,
            'stack' => [
                ['dir' => '../..', 'offset' => 0],
            ],
        ];
        $result = BulkConvertScanner::scan($this->roots(), $options, $cursor, 10, 100);

        $sources = [];
        foreach ($result['files'] as $file) {
            $sources[] = $file['relative'];
        }
        $this->assertSame(['inside.jpg'], $sources);
    }
}
