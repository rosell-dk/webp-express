<?php

use PHPUnit\Framework\TestCase;
use WebPExpress\BulkConvert;
use WebPExpress\BulkConvertJob;
use WebPExpress\ImageRoots;

/**
 * Tests for the bounded scan-and-convert loop, with the conversion injected.
 *
 * The loop is what decides whether a run continues across scan batches or
 * stops after the first one, so it is tested against a real tree with more
 * files than one scan batch (BULK_SCAN_MAX_FILES).
 *
 * @covers \WebPExpress\BulkConvert
 */
class BulkConvertTickTest extends TestCase
{
    private $base;
    private $uploads;
    private $cache;

    protected function setUp(): void
    {
        $tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $this->base = $tmp . '/webpexpress-tick-' . bin2hex(random_bytes(4));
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

    private function listOptions()
    {
        return [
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
    }

    private function runJob(&$job, $convertFile, $maxCalls = 200)
    {
        $roots = [['groupName' => 'uploads', 'root' => $this->uploads]];
        $options = $this->listOptions();
        $calls = 0;

        while ($job['status'] === 'running') {
            BulkConvert::runConversionLoop(
                $job,
                $roots,
                $options,
                microtime(true) + 1000,
                $convertFile
            );
            $calls++;
            if ($calls > $maxCalls) {
                $this->fail('The conversion loop did not finish');
            }
        }
        return $calls;
    }

    public function testEveryUnconvertedFileIsConvertedAcrossScanBatches()
    {
        // More files than one scan batch (BULK_SCAN_MAX_FILES is 100), so the
        // run has to continue after the first batch.
        for ($i = 0; $i < 250; $i++) {
            $this->createFile($this->uploads . '/2024/' . ($i % 7) . '/' . $i . '.jpg');
        }

        $job = BulkConvertJob::create('convert', 3, 'hash');
        $converted = [];
        $convertFile = function ($file, $mode) use (&$converted) {
            $converted[] = $file['source'];
            return ['success' => true, 'filesize-original' => 100, 'filesize-webp' => 50];
        };

        $calls = $this->runJob($job, $convertFile);

        $this->assertGreaterThan(1, $calls);
        $this->assertCount(250, $converted);
        $this->assertCount(250, array_unique($converted));
        $this->assertSame('done', $job['status']);
        $this->assertSame(250, $job['counters']['converted']);
    }

    public function testAFailedFileIsRecordedAndTheRunContinues()
    {
        for ($i = 0; $i < 120; $i++) {
            $this->createFile($this->uploads . '/' . $i . '.jpg');
        }

        $job = BulkConvertJob::create('convert', 3, 'hash');
        $attempts = [];
        $convertFile = function ($file, $mode) use (&$attempts) {
            $attempts[] = $file['source'];
            if (count($attempts) === 1) {
                return ['success' => false, 'msg' => 'boom'];
            }
            return ['success' => true, 'filesize-original' => 100, 'filesize-webp' => 50];
        };

        $this->runJob($job, $convertFile);

        $this->assertSame('done', $job['status']);
        $this->assertSame(119, $job['counters']['converted']);
        $this->assertSame(1, $job['counters']['failed']);
        // The failed source is not retried within the same job.
        $this->assertCount(120, $attempts);
        $this->assertCount(120, array_unique($attempts));
    }
}
