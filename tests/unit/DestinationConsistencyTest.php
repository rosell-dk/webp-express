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
}
