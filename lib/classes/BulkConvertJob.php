<?php

namespace WebPExpress;

/**
 * Persistent state of a Bulk Convert / Bulk Reconvert job.
 *
 * One non-autoloaded option holds the whole job: cursor, the pending batch,
 * counters and a capped failure list. It is deliberately small. Raw source
 * paths stay on the server; publicState() is the JSON-safe view for the
 * browser.
 *
 * PHP 5.6-compatible.
 */
class BulkConvertJob
{
    const OPTION_NAME = 'webp-express-bulk-job';
    const LOCK_OPTION_NAME = 'webp-express-bulk-job-lock';
    const FAILURES_MAX = 100;
    const PENDING_MAX = 200;
    const RECENT_RESULTS_MAX = 20;

    public static function sanitizeMode($mode)
    {
        return ($mode === 'reconvert' ? 'reconvert' : 'convert');
    }

    public static function sanitizeImageTypes($imageTypes)
    {
        $imageTypes = (int) $imageTypes;
        return in_array($imageTypes, [1, 2, 3], true) ? $imageTypes : 3;
    }

    /**
     * A fresh job in its initial state.
     */
    public static function create($mode, $imageTypes, $configHash, $now = null)
    {
        if (is_null($now)) {
            $now = time();
        }

        return [
            'version' => 1,
            'id' => md5(uniqid(mt_rand(), true)),
            'created' => (int) $now,
            'updated' => (int) $now,
            'status' => 'running',
            'mode' => self::sanitizeMode($mode),
            'imageTypes' => self::sanitizeImageTypes($imageTypes),
            'configHash' => (string) $configHash,
            'cursor' => BulkConvertScanner::initialCursor(),
            'pending' => null,
            'counters' => [
                'found' => 0,
                'converted' => 0,
                'failed' => 0,
                'skipped' => 0,
            ],
            'sizes' => [
                'original' => 0,
                'webp' => 0,
            ],
            'failures' => [],
            'lastError' => null,
            'library' => [
                'images' => 0,
                'converted' => 0,
                'missing' => 0,
            ],
            'recentResults' => [],
        ];
    }

    /**
     * Validate and fill in a job loaded from storage. Returns null when the
     * value is not a job at all.
     */
    public static function sanitize($state)
    {
        if (!is_array($state) || !isset($state['id']) || !is_string($state['id'])) {
            return null;
        }

        $statuses = ['running', 'paused', 'done', 'stopped'];
        $status = isset($state['status']) ? $state['status'] : 'stopped';
        if (!in_array($status, $statuses, true)) {
            $status = 'stopped';
        }

        $clean = [
            'version' => 1,
            'id' => $state['id'],
            'created' => isset($state['created']) ? (int) $state['created'] : 0,
            'updated' => isset($state['updated']) ? (int) $state['updated'] : 0,
            'status' => $status,
            'mode' => self::sanitizeMode(isset($state['mode']) ? $state['mode'] : 'convert'),
            'imageTypes' => self::sanitizeImageTypes(isset($state['imageTypes']) ? $state['imageTypes'] : 3),
            'configHash' => isset($state['configHash']) ? (string) $state['configHash'] : '',
            'cursor' => (
                isset($state['cursor']) && is_array($state['cursor'])
                    ? $state['cursor']
                    : BulkConvertScanner::initialCursor()
            ),
            'pending' => null,
            'counters' => [
                'found' => 0,
                'converted' => 0,
                'failed' => 0,
                'skipped' => 0,
            ],
            'sizes' => [
                'original' => 0,
                'webp' => 0,
            ],
            'failures' => [],
            'lastError' => (
                isset($state['lastError']) && is_string($state['lastError'])
                    ? $state['lastError']
                    : null
            ),
        ];

        if (isset($state['counters']) && is_array($state['counters'])) {
            foreach (['found', 'converted', 'failed', 'skipped'] as $key) {
                $clean['counters'][$key] = isset($state['counters'][$key])
                    ? max(0, (int) $state['counters'][$key])
                    : 0;
            }
        }
        if (isset($state['sizes']) && is_array($state['sizes'])) {
            foreach (['original', 'webp'] as $key) {
                $clean['sizes'][$key] = isset($state['sizes'][$key])
                    ? max(0, (int) $state['sizes'][$key])
                    : 0;
            }
        }

        if (
            isset($state['pending']) && is_array($state['pending']) &&
            isset($state['pending']['files']) && is_array($state['pending']['files'])
        ) {
            $files = [];
            foreach ($state['pending']['files'] as $file) {
                if (!is_array($file) || !isset($file['source']) || !is_string($file['source'])) {
                    continue;
                }
                $files[] = $file;
                if (count($files) >= self::PENDING_MAX) {
                    break;
                }
            }
            if (count($files) > 0) {
                $next = isset($state['pending']['next']) ? (int) $state['pending']['next'] : 0;
                $clean['pending'] = [
                    'files' => $files,
                    'scanCursor' => (
                        isset($state['pending']['scanCursor']) && is_array($state['pending']['scanCursor'])
                            ? $state['pending']['scanCursor']
                            : BulkConvertScanner::initialCursor()
                    ),
                    'next' => max(0, min(count($files), $next)),
                    'scanDone' => !empty($state['pending']['scanDone']),
                ];
            }
        }

        if (isset($state['failures']) && is_array($state['failures'])) {
            foreach ($state['failures'] as $failure) {
                if (!is_array($failure) || !isset($failure['source'])) {
                    continue;
                }
                $clean['failures'][] = [
                    'source' => (string) $failure['source'],
                    'display' => isset($failure['display']) ? (string) $failure['display'] : '',
                    'message' => isset($failure['message']) ? (string) $failure['message'] : '',
                ];
                if (count($clean['failures']) >= self::FAILURES_MAX) {
                    break;
                }
            }
        }

        if (isset($state['library']) && is_array($state['library'])) {
            foreach (['images', 'converted', 'missing'] as $key) {
                $clean['library'][$key] = isset($state['library'][$key])
                    ? max(0, (int) $state['library'][$key])
                    : 0;
            }
        }

        if (isset($state['recentResults']) && is_array($state['recentResults'])) {
            foreach ($state['recentResults'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $clean['recentResults'][] = [
                    'file' => isset($entry['file']) ? (string) $entry['file'] : '',
                    'success' => !empty($entry['success']),
                    'message' => isset($entry['message']) ? (string) $entry['message'] : '',
                    'original' => isset($entry['original']) ? (int) $entry['original'] : 0,
                    'webp' => isset($entry['webp']) ? (int) $entry['webp'] : 0,
                    'time' => isset($entry['time']) ? (int) $entry['time'] : 0,
                ];
                if (count($clean['recentResults']) >= self::RECENT_RESULTS_MAX) {
                    break;
                }
            }
        }

        return $clean;
    }

    /**
     * The JSON-safe view sent to the browser. No raw filesystem paths.
     */
    public static function publicState($state)
    {
        $pendingRemaining = 0;
        if (is_array($state['pending'])) {
            $pendingRemaining = max(
                0,
                count($state['pending']['files']) - (int) $state['pending']['next']
            );
        }

        $failures = [];
        foreach ($state['failures'] as $failure) {
            $failures[] = [
                'file' => $failure['display'],
                'message' => $failure['message'],
            ];
        }

        return [
            'id' => $state['id'],
            'status' => $state['status'],
            'mode' => $state['mode'],
            'imageTypes' => $state['imageTypes'],
            'counters' => $state['counters'],
            'sizes' => $state['sizes'],
            'pending' => $pendingRemaining,
            'failures' => $failures,
            'lastError' => $state['lastError'],
            'updated' => $state['updated'],
            'library' => $state['library'],
            'recentResults' => $state['recentResults'],
        ];
    }

    /**
     * Record one conversion result on the job.
     *
     * @param array $state   The job (modified in place)
     * @param array $file    ['source' => raw path, 'display' => UTF-8 name]
     * @param array $result  The result from Convert::convertFile()
     */
    public static function recordConversion(&$state, $file, $result)
    {
        $success = !empty($result['success']);
        $message = '';

        if ($success) {
            $state['counters']['converted']++;
            $state['sizes']['original'] += isset($result['filesize-original'])
                ? (int) $result['filesize-original']
                : 0;
            $state['sizes']['webp'] += isset($result['filesize-webp'])
                ? (int) $result['filesize-webp']
                : 0;
        } else {
            $state['counters']['failed']++;
            $message = (
                isset($result['msg']) && is_string($result['msg']) && $result['msg'] !== ''
                    ? $result['msg']
                    : 'The conversion failed without a message.'
            );
            $message = Utf8Util::toValidUtf8($message);
            $state['lastError'] = $message;
            self::recordFailure(
                $state,
                $file['source'],
                isset($file['display']) ? $file['display'] : '',
                $message
            );
        }

        $state['recentResults'][] = [
            'file' => Utf8Util::toValidUtf8(isset($file['display']) ? $file['display'] : ''),
            'success' => $success,
            'message' => $message,
            'original' => isset($result['filesize-original']) ? (int) $result['filesize-original'] : 0,
            'webp' => isset($result['filesize-webp']) ? (int) $result['filesize-webp'] : 0,
            'time' => time(),
        ];
        while (count($state['recentResults']) > self::RECENT_RESULTS_MAX) {
            array_shift($state['recentResults']);
        }
    }

    /**
     * Add a failure, keeping the list capped and free of duplicates.
     */
    public static function recordFailure(&$state, $source, $display, $message)
    {
        foreach ($state['failures'] as $failure) {
            if ($failure['source'] === $source) {
                return;
            }
        }

        $state['failures'][] = [
            'source' => $source,
            'display' => Utf8Util::toValidUtf8($display),
            'message' => Utf8Util::toValidUtf8($message),
        ];
        while (count($state['failures']) > self::FAILURES_MAX) {
            array_shift($state['failures']);
        }
    }

    /**
     * Add one scanner tally to the library counters. Called once per scan
     * batch, at the same checkpoint as the cursor, so a redone tick does not
     * double count.
     */
    public static function addToLibrary(&$state, $stats)
    {
        if (!is_array($stats)) {
            return;
        }
        foreach (['images', 'converted', 'missing'] as $key) {
            $state['library'][$key] += isset($stats[$key]) ? max(0, (int) $stats[$key]) : 0;
        }
    }

    /**
     * Failed sources as a lookup map, so a re-scan does not retry them.
     */
    public static function getFailedSources($state)
    {
        $map = [];
        foreach ($state['failures'] as $failure) {
            $map[$failure['source']] = true;
        }
        return $map;
    }

    /**
     * Move a freshly converted file over the old one.
     *
     * rename() is atomic where it works. Some Windows/PHP combinations cannot
     * rename over an existing file; there a copy is used instead. The old file
     * is only touched when the new one exists, so a failure leaves it intact.
     *
     * @return bool  Whether the destination now holds the new file
     */
    public static function replaceConvertedFile($tempDestination, $destination)
    {
        if (@rename($tempDestination, $destination)) {
            return true;
        }
        if (!@copy($tempDestination, $destination)) {
            return false;
        }
        @unlink($tempDestination);
        return true;
    }

    public static function isFinished($state)
    {
        return in_array($state['status'], ['done', 'stopped'], true);
    }

    /**
     * Load the stored job (or null).
     */
    public static function load()
    {
        if (!function_exists('get_option')) {
            return null;
        }
        return self::sanitize(get_option(self::OPTION_NAME));
    }

    public static function save($state)
    {
        if (!function_exists('update_option')) {
            return;
        }
        $state['updated'] = time();
        // Non-autoloaded: this is only read on the settings page. WordPress 4.0
        // ignores the third argument, older behaviour is just autoloading it.
        update_option(self::OPTION_NAME, $state, false);
    }

    public static function delete()
    {
        if (function_exists('delete_option')) {
            delete_option(self::OPTION_NAME);
        }
    }
}
