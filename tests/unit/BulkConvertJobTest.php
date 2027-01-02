<?php

use PHPUnit\Framework\TestCase;
use WebPExpress\BulkConvertJob;

/**
 * Tests for the persistent Bulk Convert job state.
 *
 * Storage (WordPress options) and the runner are not exercised here; these
 * pin the pure state transitions: counters, failure capping, the JSON-safe
 * public view and defensive loading of a stored job.
 *
 * @covers \WebPExpress\BulkConvertJob
 */
class BulkConvertJobTest extends TestCase
{
    public function testCreateStartsRunningWithEmptyCounters()
    {
        $job = BulkConvertJob::create('convert', 3, 'hash', 1000);

        $this->assertSame('running', $job['status']);
        $this->assertSame('convert', $job['mode']);
        $this->assertSame(3, $job['imageTypes']);
        $this->assertSame('hash', $job['configHash']);
        $this->assertSame(1000, $job['created']);
        $this->assertSame(
            ['found' => 0, 'converted' => 0, 'failed' => 0, 'skipped' => 0],
            $job['counters']
        );
        $this->assertNull($job['pending']);
        $this->assertSame(0, $job['cursor']['rootIndex']);
    }

    public function testCreateSanitizesModeAndImageTypes()
    {
        $job = BulkConvertJob::create('something-else', 9, 'hash');

        $this->assertSame('convert', $job['mode']);
        $this->assertSame(3, $job['imageTypes']);
    }

    public function testImageTypesAcceptsOnlyJpegPngOrBoth()
    {
        $this->assertSame(1, BulkConvertJob::sanitizeImageTypes(1));
        $this->assertSame(2, BulkConvertJob::sanitizeImageTypes('2'));
        $this->assertSame(3, BulkConvertJob::sanitizeImageTypes(3));
        $this->assertSame(3, BulkConvertJob::sanitizeImageTypes(0));
        $this->assertSame(3, BulkConvertJob::sanitizeImageTypes(7));
    }

    public function testRecordSuccessfulConversionAddsSizes()
    {
        $job = BulkConvertJob::create('convert', 3, 'hash');
        $file = ['source' => '/uploads/a.jpg', 'display' => 'a.jpg'];

        BulkConvertJob::recordConversion($job, $file, [
            'success' => true,
            'filesize-original' => 1000,
            'filesize-webp' => 250,
        ]);

        $this->assertSame(1, $job['counters']['converted']);
        $this->assertSame(0, $job['counters']['failed']);
        $this->assertSame(1000, $job['sizes']['original']);
        $this->assertSame(250, $job['sizes']['webp']);
    }

    public function testRecordFailedConversionKeepsTheMessage()
    {
        $job = BulkConvertJob::create('convert', 3, 'hash');
        $file = ['source' => '/uploads/bad.jpg', 'display' => 'bad.jpg'];

        BulkConvertJob::recordConversion($job, $file, [
            'success' => false,
            'msg' => 'Memory exhausted',
        ]);

        $this->assertSame(1, $job['counters']['failed']);
        $this->assertSame('Memory exhausted', $job['lastError']);
        $this->assertCount(1, $job['failures']);
        $this->assertSame('bad.jpg', $job['failures'][0]['display']);
        $this->assertTrue(BulkConvertJob::getFailedSources($job)['/uploads/bad.jpg']);
    }

    public function testFailuresAreNotDuplicatedAndAreCapped()
    {
        $job = BulkConvertJob::create('convert', 3, 'hash');

        BulkConvertJob::recordFailure($job, '/uploads/a.jpg', 'a.jpg', 'first');
        BulkConvertJob::recordFailure($job, '/uploads/a.jpg', 'a.jpg', 'second');
        $this->assertCount(1, $job['failures']);
        $this->assertSame('first', $job['failures'][0]['message']);

        for ($i = 0; $i < BulkConvertJob::FAILURES_MAX + 5; $i++) {
            BulkConvertJob::recordFailure($job, '/uploads/f' . $i . '.jpg', 'f' . $i . '.jpg', 'x');
        }
        $this->assertCount(BulkConvertJob::FAILURES_MAX, $job['failures']);
        // The oldest entries are dropped, the newest kept.
        $this->assertSame(
            'f' . (BulkConvertJob::FAILURES_MAX + 4) . '.jpg',
            $job['failures'][BulkConvertJob::FAILURES_MAX - 1]['display']
        );
    }

    public function testPublicStateHidesRawPaths()
    {
        $job = BulkConvertJob::create('reconvert', 2, 'hash');
        $job['pending'] = [
            'files' => [
                ['source' => '/uploads/raw-a.jpg', 'display' => 'a.jpg'],
                ['source' => '/uploads/raw-b.jpg', 'display' => 'b.jpg'],
            ],
            'scanCursor' => ['rootIndex' => 0, 'stack' => []],
            'next' => 1,
            'scanDone' => false,
        ];
        BulkConvertJob::recordFailure($job, '/uploads/raw-c.jpg', 'c.jpg', 'nope');

        $public = BulkConvertJob::publicState($job);
        $json = json_encode($public);

        $this->assertSame(1, $public['pending']);
        $this->assertSame('reconvert', $public['mode']);
        $this->assertSame(2, $public['imageTypes']);
        $this->assertSame([['file' => 'c.jpg', 'message' => 'nope']], $public['failures']);
        $this->assertStringNotContainsString('raw-a.jpg', $json);
        $this->assertStringNotContainsString('raw-c.jpg', $json);
        $this->assertStringNotContainsString('cursor', $json);
    }

    public function testSanitizeRejectsNonJobsAndFillsDefaults()
    {
        $this->assertNull(BulkConvertJob::sanitize('nope'));
        $this->assertNull(BulkConvertJob::sanitize([]));

        $job = BulkConvertJob::sanitize(['id' => 'abc']);
        $this->assertSame('abc', $job['id']);
        $this->assertSame('stopped', $job['status']);
        $this->assertSame('convert', $job['mode']);
        $this->assertSame(3, $job['imageTypes']);
        $this->assertNull($job['pending']);
        $this->assertSame([], $job['failures']);
    }

    public function testSanitizeClampsPendingPointer()
    {
        $job = BulkConvertJob::sanitize([
            'id' => 'abc',
            'status' => 'weird',
            'pending' => [
                'files' => [
                    ['source' => '/uploads/a.jpg'],
                ],
                'scanCursor' => ['rootIndex' => 2, 'stack' => []],
                'next' => 99,
                'scanDone' => true,
            ],
        ]);

        $this->assertSame('stopped', $job['status']);
        $this->assertSame(1, $job['pending']['next']);
        $this->assertTrue($job['pending']['scanDone']);
    }

    public function testSanitizeDropsPendingWithoutUsableFiles()
    {
        $job = BulkConvertJob::sanitize([
            'id' => 'abc',
            'pending' => [
                'files' => [['nope' => true]],
                'scanCursor' => [],
                'next' => 0,
            ],
        ]);

        $this->assertNull($job['pending']);
    }

    public function testReplaceConvertedFileKeepsTheOldFileOnFailure()
    {
        $dir = sys_get_temp_dir() . '/webpexpress-replace-' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $destination = $dir . '/a.webp';
        file_put_contents($destination, 'old');

        // The temp file does not exist: the old destination must survive.
        $this->assertFalse(BulkConvertJob::replaceConvertedFile($dir . '/missing.webp', $destination));
        $this->assertSame('old', file_get_contents($destination));

        file_put_contents($dir . '/new.webp', 'new');
        $this->assertTrue(BulkConvertJob::replaceConvertedFile($dir . '/new.webp', $destination));
        $this->assertSame('new', file_get_contents($destination));
        $this->assertFalse(file_exists($dir . '/new.webp'));

        unlink($destination);
        rmdir($dir);
    }

    public function testRecentResultsAreCappedAndKeptInPublicState()
    {
        $job = BulkConvertJob::create('convert', 3, 'hash');
        for ($i = 0; $i < BulkConvertJob::RECENT_RESULTS_MAX + 5; $i++) {
            BulkConvertJob::recordConversion(
                $job,
                ['source' => '/uploads/a' . $i . '.jpg', 'display' => 'a' . $i . '.jpg'],
                ['success' => true, 'filesize-original' => 100, 'filesize-webp' => 50]
            );
        }

        $this->assertCount(BulkConvertJob::RECENT_RESULTS_MAX, $job['recentResults']);
        $this->assertSame(
            'a' . (BulkConvertJob::RECENT_RESULTS_MAX + 4) . '.jpg',
            $job['recentResults'][BulkConvertJob::RECENT_RESULTS_MAX - 1]['file']
        );

        $public = BulkConvertJob::publicState($job);
        $this->assertSame($job['recentResults'], $public['recentResults']);
        $this->assertStringNotContainsString('/uploads/', json_encode($public));
    }

    public function testSanitizeNormalizesRecentResults()
    {
        $job = BulkConvertJob::sanitize([
            'id' => 'abc',
            'recentResults' => [
                ['file' => 'a.jpg', 'success' => 1, 'message' => 'ok', 'original' => '10', 'webp' => 5],
                'garbage',
            ],
        ]);

        $this->assertCount(1, $job['recentResults']);
        $this->assertTrue($job['recentResults'][0]['success']);
        $this->assertSame(10, $job['recentResults'][0]['original']);
    }

    public function testLibraryCountersAccumulate()
    {
        $job = BulkConvertJob::create('convert', 3, 'hash');
        BulkConvertJob::addToLibrary($job, ['images' => 3, 'converted' => 2, 'missing' => 1]);
        BulkConvertJob::addToLibrary($job, ['images' => 2, 'converted' => 0, 'missing' => 2]);

        $this->assertSame(['images' => 5, 'converted' => 2, 'missing' => 3], $job['library']);
        $this->assertSame($job['library'], BulkConvertJob::publicState($job)['library']);
    }

    public function testIsFinished()
    {
        $job = BulkConvertJob::create('convert', 3, 'hash');
        $this->assertFalse(BulkConvertJob::isFinished($job));

        $job['status'] = 'done';
        $this->assertTrue(BulkConvertJob::isFinished($job));

        $job['status'] = 'paused';
        $this->assertFalse(BulkConvertJob::isFinished($job));

        $job['status'] = 'stopped';
        $this->assertTrue(BulkConvertJob::isFinished($job));
    }
}
