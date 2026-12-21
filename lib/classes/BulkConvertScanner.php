<?php

namespace WebPExpress;

/**
 * Paginated walk of the image roots.
 *
 * The cursor is a depth-first search stack: each frame is a directory that is
 * still being read plus the offset of entries already consumed in it. Only the
 * ancestors of the directory currently being scanned are on the stack, never
 * its siblings: when a subdirectory is finished it is popped and the parent
 * continues at the entry after it.
 *
 * This makes the state small (the depth of the tree) and serializable, so a
 * scan can be spread over many requests. Each call examines a bounded number
 * of directory entries and returns a bounded number of files.
 *
 * Order is filesystem order, not sorted. If the tree changes during a scan a
 * file can be returned twice or missed once: duplicates are harmless (Bulk
 * Convert checks the destination again) and missed files are found next run.
 *
 * Runtime code, so PHP 5.6-compatible.
 */
class BulkConvertScanner
{
    /**
     * Cursor for a scan that has not started.
     */
    public static function initialCursor()
    {
        return [
            'rootIndex' => 0,
            'stack' => [],
        ];
    }

    /**
     * Scan the next batch.
     *
     * @param  array  $roots        List of ['groupName' => string, 'root' => absolute path]
     * @param  array  $listOptions  Listing options, same shape as for BulkConvert::getListRecursively()
     * @param  array  $cursor       Cursor from a previous call (or initialCursor())
     * @param  int    $maxFiles     Maximum number of matching files to return
     * @param  int    $maxEntries   Maximum number of directory entries to examine
     * @return array  ['files' => array, 'cursor' => array, 'done' => bool,
     *                 'entriesExamined' => int, 'dirsScanned' => int]
     */
    public static function scan($roots, &$listOptions, $cursor, $maxFiles = 500, $maxEntries = 50000)
    {
        $roots = is_array($roots) ? array_values($roots) : [];
        $maxFiles = max(1, (int) $maxFiles);
        $maxEntries = max(1, (int) $maxEntries);

        $state = self::sanitizeCursor($cursor);
        $rootIndex = $state['rootIndex'];
        $stack = $state['stack'];

        // The cursor only stores relative paths, so the absolute root has to
        // be restored on every call (also when resuming a non-empty stack).
        if ($rootIndex < count($roots)) {
            $listOptions['root'] = rtrim(
                str_replace('\\', '/', $roots[$rootIndex]['root']),
                '/'
            );
        }

        $maxDepth = isset($listOptions['filter']['max-depth']) ?
            (int) $listOptions['filter']['max-depth'] :
            (isset($listOptions['max-depth']) ? (int) $listOptions['max-depth'] : 100);

        $files = [];
        $entriesExamined = 0;
        $dirsScanned = 0;
        $stats = [
            'images' => 0,
            'converted' => 0,
            'missing' => 0,
        ];

        while ((count($files) < $maxFiles) && ($entriesExamined < $maxEntries)) {
            if ($rootIndex >= count($roots)) {
                $stack = [];
                break;
            }

            if (count($stack) == 0) {
                $listOptions['root'] = rtrim(
                    str_replace('\\', '/', $roots[$rootIndex]['root']),
                    '/'
                );
                $stack[] = ['dir' => '.', 'offset' => 0];
            }

            $topIndex = count($stack) - 1;
            $relDir = $stack[$topIndex]['dir'];
            $offset = $stack[$topIndex]['offset'];
            $depth = $topIndex;  // the root frame is depth 0

            $dir = PathHelper::canonicalize($listOptions['root'] . '/' . $relDir);

            if (!@file_exists($dir) || !@is_dir($dir)) {
                array_pop($stack);
                if (count($stack) == 0) {
                    $rootIndex++;
                }
                continue;
            }

            try {
                $iterator = new \FilesystemIterator($dir);
                if ($offset > 0) {
                    $iterator->seek($offset);
                }
            } catch (\Exception $e) {
                // Offset is past the end (entries were removed) or unreadable.
                array_pop($stack);
                if (count($stack) == 0) {
                    $rootIndex++;
                }
                continue;
            }

            $dirsScanned++;
            $descended = false;

            while ($iterator->valid() && ($entriesExamined < $maxEntries) && (count($files) < $maxFiles)) {
                $filename = $iterator->getFilename();
                $path = $dir . '/' . $filename;
                $offset++;
                $entriesExamined++;

                if (@is_dir($path)) {
                    if ($depth < $maxDepth) {
                        // Bookmark where the parent should continue after the child.
                        $stack[$topIndex] = ['dir' => $relDir, 'offset' => $offset];
                        $stack[] = [
                            'dir' => ($relDir == '.' ? $filename : $relDir . '/' . $filename),
                            'offset' => 0,
                        ];
                        $descended = true;
                        break;
                    }
                } else {
                    $evaluation = BulkConvert::evaluateFile($path, $listOptions);
                    if (!empty($evaluation['isImage'])) {
                        $stats['images']++;
                        if ($evaluation['destinationExists']) {
                            $stats['converted']++;
                        } else {
                            $stats['missing']++;
                        }
                    }
                    if ($evaluation['include']) {
                        $files[] = [
                            'groupName' => $roots[$rootIndex]['groupName'],
                            'root' => $listOptions['root'],
                            'relative' => ($relDir == '.' ? $filename : $relDir . '/' . $filename),
                            'source' => $path,
                            'destination' => $evaluation['destination'],
                            'destinationExists' => $evaluation['destinationExists'],
                        ];
                    }
                }

                $iterator->next();
            }

            if (!$descended) {
                if (!$iterator->valid()) {
                    array_pop($stack);
                    if (count($stack) == 0) {
                        $rootIndex++;
                    }
                } else {
                    // Stopped because of a budget; keep the position for next time.
                    $stack[$topIndex] = ['dir' => $relDir, 'offset' => $offset];
                }
            }
        }

        return [
            'files' => $files,
            'cursor' => [
                'rootIndex' => $rootIndex,
                'stack' => $stack,
            ],
            'done' => ($rootIndex >= count($roots)),
            'entriesExamined' => $entriesExamined,
            'dirsScanned' => $dirsScanned,
            'stats' => $stats,
        ];
    }

    /**
     * Validate a cursor that may have been loaded from storage or posted.
     * Relative directory names are kept as raw bytes (they may not be UTF-8),
     * but traversal outside the root is rejected.
     */
    private static function sanitizeCursor($cursor)
    {
        if (!is_array($cursor) || !isset($cursor['rootIndex']) || !isset($cursor['stack'])) {
            return self::initialCursor();
        }

        $stack = [];
        if (is_array($cursor['stack'])) {
            foreach ($cursor['stack'] as $frame) {
                if (!is_array($frame) || !isset($frame['dir']) || !isset($frame['offset'])) {
                    continue;
                }
                $dir = self::sanitizeRelDir($frame['dir']);
                if ($dir === false) {
                    continue;
                }
                $stack[] = [
                    'dir' => $dir,
                    'offset' => max(0, (int) $frame['offset']),
                ];
            }
        }

        return [
            'rootIndex' => max(0, (int) $cursor['rootIndex']),
            'stack' => $stack,
        ];
    }

    /**
     * Normalize a relative directory. Returns false for paths that try to
     * leave the root.
     *
     * @return string|false
     */
    private static function sanitizeRelDir($dir)
    {
        $dir = str_replace('\\', '/', (string) $dir);
        $parts = explode('/', $dir);
        $clean = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return false;
            }
            $clean[] = $part;
        }
        return (count($clean) == 0 ? '.' : implode('/', $clean));
    }
}
