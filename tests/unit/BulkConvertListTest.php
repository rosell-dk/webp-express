<?php

use PHPUnit\Framework\TestCase;
use WebPExpress\BulkConvert;
use WebPExpress\ImageRoots;

/**
 * Tests for the file listing behind Bulk Convert.
 *
 * BulkConvert::getListRecursively() is what the bulk converter uses both to
 * decide which files still need conversion and to build the queue. A wrong
 * answer here is what makes a run restart from the beginning or miss files.
 *
 * Every test gets a fresh fixture in the system temp dir. Paths use forward
 * slashes only (also on Windows), like the plugin code does.
 *
 * Destination checks are exercised in "mingled" mode, where the destination
 * is next to the source, so no document root is involved.
 *
 * @covers \WebPExpress\BulkConvert
 */
class BulkConvertListTest extends TestCase
{
    private $base;
    private $uploads;
    private $cache;

    protected function setUp(): void
    {
        $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $this->base = $tmp . '/webpexpress-bulk-' . bin2hex(random_bytes(4));
        $this->uploads = $this->base . '/uploads';
        $this->cache = $this->base . '/webp-express';

        mkdir($this->uploads . '/2024/01', 0777, true);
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
            'root' => $this->uploads,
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

    private function listFiles($overrides = [])
    {
        $options = $this->listOptions($overrides);
        $files = BulkConvert::getListRecursively('.', $options);
        sort($files);
        return $files;
    }

    public function testListsUnconvertedJpegAndPngRecursively()
    {
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/b.png');
        $this->createFile($this->uploads . '/2024/01/c.jpg');
        $this->createFile($this->uploads . '/note.txt');
        $this->createFile($this->uploads . '/already.webp');

        $this->assertSame(
            ['2024/01/c.jpg', 'a.jpg', 'b.png'],
            $this->listFiles()
        );
    }

    public function testSkipsAlreadyConvertedWhenAppendingExtension()
    {
        $this->createFile($this->uploads . '/converted.jpg');
        $this->createFile($this->uploads . '/converted.jpg.webp');
        $this->createFile($this->uploads . '/pending.jpg');

        $this->assertSame(['pending.jpg'], $this->listFiles());
    }

    public function testSetExtensionLooksForReplacedExtension()
    {
        // With "set", a.jpg is converted to a.webp - a.jpg.webp is irrelevant.
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/a.webp');
        $this->createFile($this->uploads . '/b.png');
        $this->createFile($this->uploads . '/b.png.webp');

        $this->assertSame(['b.png'], $this->listFiles(['ext' => 'set']));
    }

    public function testOnlyConvertedFilter()
    {
        $this->createFile($this->uploads . '/done.jpg');
        $this->createFile($this->uploads . '/done.jpg.webp');
        $this->createFile($this->uploads . '/todo.jpg');

        $options = [
            'filter' => [
                'only-converted' => true,
                'only-unconverted' => false,
                'image-types' => 3,
                'max-depth' => 100,
            ],
        ];

        $this->assertSame(['done.jpg'], $this->listFiles($options));
    }

    public function testImageTypesCanLimitToJpeg()
    {
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/b.png');

        $options = [
            'filter' => [
                'only-converted' => false,
                'only-unconverted' => true,
                'image-types' => 1,
                'max-depth' => 100,
            ],
        ];

        $this->assertSame(['a.jpg'], $this->listFiles($options));
    }

    public function testImageTypesCanLimitToPng()
    {
        $this->createFile($this->uploads . '/a.jpg');
        $this->createFile($this->uploads . '/b.png');

        $options = [
            'filter' => [
                'only-converted' => false,
                'only-unconverted' => true,
                'image-types' => 2,
                'max-depth' => 100,
            ],
        ];

        $this->assertSame(['b.png'], $this->listFiles($options));
    }

    public function testUtf8FilenameIsReturnedAsValidJsonInput()
    {
        $name = 'æøå-ß-日本.jpg';
        $this->createFile($this->uploads . '/' . $name);

        $files = $this->listFiles();

        $this->assertSame([$name], $files);
        $this->assertNotFalse(json_encode($files, JSON_UNESCAPED_UNICODE));
    }

    public function testMissingRootReturnsEmptyList()
    {
        $options = $this->listOptions(['root' => $this->base . '/does-not-exist']);

        $this->assertSame([], BulkConvert::getListRecursively('.', $options));
    }

    /**
     * Non-flattened mode is used by the File Manager tree (WCFMApi). It must
     * return a lazy tree: one level of children, then only "isEmpty" markers.
     */
    public function testNonFlattenedTreeReturnsLazyChildren()
    {
        $this->createFile($this->uploads . '/2024/01/a.jpg');

        $options = $this->listOptions([
            'flattenList' => false,
        ]);
        $options['filter']['max-depth'] = 1;
        $tree = BulkConvert::getListRecursively('.', $options);

        $this->assertCount(1, $tree);
        $this->assertSame('2024', $tree[0]['name']);
        $this->assertTrue($tree[0]['isDir']);
        $this->assertFalse($tree[0]['isEmpty']);

        $this->assertCount(1, $tree[0]['children']);
        $this->assertSame('01', $tree[0]['children'][0]['name']);
        $this->assertTrue($tree[0]['children'][0]['isDir']);
        $this->assertFalse($tree[0]['children'][0]['isEmpty']);
        $this->assertArrayNotHasKey('children', $tree[0]['children'][0]);
    }

    public function testNonFlattenedTreeMarksEmptyFolder()
    {
        mkdir($this->uploads . '/empty', 0777, true);

        $options = $this->listOptions([
            'flattenList' => false,
        ]);
        $options['filter']['max-depth'] = 1;
        $tree = BulkConvert::getListRecursively('.', $options);

        $empty = null;
        foreach ($tree as $node) {
            if ($node['name'] === 'empty') {
                $empty = $node;
            }
        }
        $this->assertNotNull($empty);
        $this->assertTrue($empty['isEmpty']);
    }
}
