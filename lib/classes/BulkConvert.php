<?php

namespace WebPExpress;

//use \Onnov\DetectEncoding\EncodingDetector;

class BulkConvert
{

    // One tick is bounded by these, so a request stays under typical PHP limits.
    const BULK_TICK_TIME_BUDGET = 20;
    const BULK_MAX_CONVERSIONS_PER_TICK = 10;
    const BULK_SCAN_MAX_FILES = 20;
    const BULK_SCAN_MAX_ENTRIES = 20000;

    public static function defaultListOptions($config)
    {
        return [
            //'root' => Paths::getUploadDirAbs(),
            'ext' => $config['destination-extension'],
            'destination-folder' => $config['destination-folder'],  /* hm, "destination-folder" is a bad name... */
            'webExpressContentDirAbs' => Paths::getWebPExpressContentDirAbs(),
            'uploadDirAbs' => Paths::getUploadDirAbs(),
            'useDocRootForStructuringCacheDir' => (($config['destination-structure'] == 'doc-root') && (Paths::canUseDocRootForStructuringCacheDir())),
            'imageRoots' => new ImageRoots(Paths::getImageRootsDefForSelectedIds($config['scope'])),   // (Paths::getImageRootsDef()
            'filter' => [
                'only-converted' => false,
                'only-unconverted' => true,
                'image-types' => $config['image-types'],
                'max-depth' => 100,
            ],
            'flattenList' => true,
        ];
    }

    /**
     *  Get grouped list of files. They are grouped by image roots.
     *
     */
    public static function getList($config, $listOptions = null)
    {

        /*
        isUploadDirMovedOutOfWPContentDir
        isUploadDirMovedOutOfAbsPath
        isPluginDirMovedOutOfAbsPath
        isPluginDirMovedOutOfWpContent
        isWPContentDirMovedOutOfAbsPath */

        if (is_null($listOptions)) {
            $listOptions = self::defaultListOptions($config);
        }

        $rootIds = Paths::filterOutSubRoots($config['scope']);

        $groups = [];
        foreach ($rootIds as $rootId) {
            $groups[] = [
                'groupName' => $rootId,
                'root' => Paths::getAbsDirById($rootId)
            ];
        }

        foreach ($groups as $i => &$group) {
            $listOptions['root'] = $group['root'];
            /*
            No use, because if uploads is in wp-content, the cache root will be different for the files in uploads (if mingled)
            $group['image-root'] = ConvertHelperIndependent::getDestinationFolder(
                $group['root'],
                $listOptions['destination-folder'],
                $listOptions['ext'],
                $listOptions['webExpressContentDirAbs'],
                $listOptions['uploadDirAbs']
            );*/
            $group['files'] = self::getListRecursively('.', $listOptions);
            //'image-root' => ConvertHelperIndependent::getDestinationFolder()
        }

        return $groups;
        //self::moveRecursively($toDir, $fromDir, $srcDir, $fromExt, $toExt);
    }

    /**
     * Decide whether a source file belongs in a list, and where its destination is.
     *
     * This is the single implementation of the extension filter, the destination
     * calculation and the "already converted" rule. It is shared by the
     * recursive lister (File Manager, WP-CLI) and the paginated scanner behind
     * Bulk Convert, so the two cannot drift apart.
     *
     * @param  string  $source       Absolute path of the source image
     * @param  array   $listOptions  Listing options. The compiled filter regex is cached in $listOptions['filter'].
     * @return array   ['include' => bool, 'destination' => string|null, 'destinationExists' => bool]
     */
    public static function evaluateFile($source, &$listOptions)
    {
        $filter = &$listOptions['filter'];

        if (!isset($filter['_regexPattern'])) {
            $imageTypes = isset($filter['image-types']) ? $filter['image-types'] : 3;
            $fileExtensions = [];
            if ($imageTypes & 1) {
                $fileExtensions[] = 'jpe?g';
            }
            if ($imageTypes & 2) {
                $fileExtensions[] = 'png';
            }
            // The "i" modifier matters: Photo.JPG is an image too.
            $filter['_regexPattern'] = '#\.(' . implode('|', $fileExtensions) . ')$#i';
        }

        if (!preg_match($filter['_regexPattern'], PathHelper::basename($source))) {
            return [
                'isImage' => false,
                'include' => false,
                'destination' => null,
                'destinationExists' => false,
            ];
        }

        $destination = ConvertHelperIndependent::getDestination(
            $source,
            $listOptions['destination-folder'],
            $listOptions['ext'],
            $listOptions['webExpressContentDirAbs'],
            $listOptions['uploadDirAbs'],
            $listOptions['useDocRootForStructuringCacheDir'],
            $listOptions['imageRoots']
        );
        $destinationExists = @file_exists($destination);

        $include = true;
        $onlyConverted = !empty($filter['only-converted']);
        $onlyUnconverted = !empty($filter['only-unconverted']);
        if ($onlyConverted || $onlyUnconverted) {
            if (!$destinationExists && $onlyConverted) {
                $include = false;
            }
            if ($destinationExists && $onlyUnconverted) {
                $include = false;
            }
        }

        return [
            'isImage' => true,
            'include' => $include,
            'destination' => $destination,
            'destinationExists' => $destinationExists,
        ];
    }

    /**
     * $filter: all | converted | not-converted. "not-converted" for example returns paths to images that has not been converted
     */
    public static function getListRecursively($relDir, &$listOptions, $depth = 0)
    {
        $dir = $listOptions['root'] . '/' . $relDir;

        // Canonicalize because dir might contain "/./", which causes file_exists to fail (#222)
        $dir = PathHelper::canonicalize($dir);

        if (!@file_exists($dir) || !@is_dir($dir)) {
            return [];
        }

        $fileIterator = new \FilesystemIterator($dir);

        $results = [];
        $filter = &$listOptions['filter'];
        $maxDepth = isset($listOptions['filter']['max-depth']) ?
            $listOptions['filter']['max-depth'] :
            (isset($listOptions['max-depth']) ? $listOptions['max-depth'] : 100);

        while ($fileIterator->valid()) {
            $filename = $fileIterator->getFilename();

            if (($filename != ".") && ($filename != "..")) {

                if (@is_dir($dir . "/" . $filename)) {
                    if ($listOptions['flattenList']) {
                        $results = array_merge($results, self::getListRecursively($relDir . "/" . $filename, $listOptions, $depth+1));
                    } else {
                        $r = [
                            'name' => $filename,
                            'isDir' => true,
                        ];
                        if ($depth > $maxDepth) {
                            return $r;  // one item is enough to determine that it is not empty
                        }
                        if ($depth < $maxDepth) {
                            $r['children'] = self::getListRecursively($relDir . "/" . $filename, $listOptions, $depth+1);
                            $r['isEmpty'] = (count($r['children']) == 0);
                        } else if ($depth == $maxDepth) {
                            $c = self::getListRecursively($relDir . "/" . $filename, $listOptions, $depth+1);
                            $r['isEmpty'] = (count($c) == 0);
                            //$r['isEmpty'] = !(new \FilesystemIterator($dir))->valid();
                        }
                        $results[] = $r;
                    }
                } else {
                    // its a file - check if its a jpeg or png

                    $evaluation = self::evaluateFile($dir . "/" . $filename, $listOptions);

                    if ($evaluation['include']) {
                        $webpExists = $evaluation['destinationExists'];
                        $path = substr($relDir . "/", 2) . $filename;   // (we cut the leading "./" off with substr)

                            // Check if the string can be encoded to json (if not: change it to a string that can)
                            if (json_encode($path, JSON_UNESCAPED_UNICODE) === false) {
                                /*
                                json_encode failed. This means that the string was not UTF-8.
                                Lets see if we can convert it to UTF-8.
                                This is however tricky business (see #471)
                                */

                                $encodedToUTF8 = false;

                                // First try library that claims to do better than mb_detect_encoding
                                /*
                                DISABLED, because Onnov EncodingDetector requires PHP 7.2
                                https://wordpress.org/support/topic/get-http-error-500-after-new-update-2/

                                if (!$encodedToUTF8) {
                                    $detector = new EncodingDetector();

                                    $dectedEncoding = $detector->getEncoding($path);

                                    if ($dectedEncoding !== 'utf-8') {
                                        if (function_exists('iconv')) {
                                            $res = iconv($dectedEncoding, 'utf-8//TRANSLIT', $path);
                                            if ($res !== false) {
                                                $path = $res;
                                                $encodedToUTF8 = true;
                                            }
                                        }
                                    }


                                    try {
                                        // iconvXtoEncoding should work now hm, issue #5 has been fixed
                                        $path = $detector->iconvXtoEncoding($path);
                                        $encodedToUTF8 = true;
                                    } catch (\Exception $e) {

                                    }
                                }*/

                                // Try mb_detect_encoding
                                if (!$encodedToUTF8) {
                                    if (function_exists('mb_convert_encoding')) {
                                        $encoding = mb_detect_encoding($path, mb_detect_order(), true);
                                    		if ($encoding) {
                                    			$path = mb_convert_encoding($path, 'UTF-8', $encoding);
                                          $encodedToUTF8 = true;
                                    		}
                                    }
                                }

                                if (!$encodedToUTF8) {
                                    /*
                                    We haven't yet succeeded in encoding to UTF-8.
                                    What should we do?
                                    1. Skip the file? (no, the user will not know about the problem then)
                                    2. Add it anyway? (no, if this string causes problems to json_encode, then we will have
                                          the same problem when encoding the entire list - result: an empty list)
                                    3. Try wp_json_encode? (no, it will fall back on "wp_check_invalid_utf8", which has a number of
                                          things we do not want)
                                    4. Encode it to UTF-8 assuming that the string is encoded in the most common encoding (Windows-1252) ?
                                          (yes, if we are lucky with the guess, it will work. If it is in another encoding, the conversion
                                          will not be correct, and the user will then know about the problem. And either way, we will
                                          have UTF-8 string, which will not break encoding of the list)
                                    */

                                    // https://stackoverflow.com/questions/6606713/json-encode-non-utf-8-strings
                                    if (function_exists('mb_convert_encoding')) {
                                        $path = mb_convert_encoding($path, "UTF-8", "Windows-1252");
                                    } elseif (function_exists('iconv')) {
                                        $path = iconv("CP1252", "UTF-8", $path);
                                    } else {
                                        // No mbstring or iconv: convert from ISO-8859-1
                                        // (extension-free replacement for the deprecated
                                        // utf8_encode(), see #642)
                                        $path = Utf8Util::utf8Encode($path);
                                    }

                                }

                            }
                            if ($listOptions['flattenList']) {
                              $results[] = $path;
                            } else {
                              $results[] = [
                                'name' => basename($path),
                                'isConverted' => $webpExists
                              ];
                              if ($depth > $maxDepth) {
                                  return $results;  // one item is enough to determine that it is not empty
                              }

                            }
                        }
                }
            }
            $fileIterator->next();
        }
        return $results;
    }

/*
    public static function convertFile($source)
    {
        $config = Config::loadConfigAndFix();
        $options = Config::generateWodOptionsFromConfigObj($config);

        $destination = ConvertHelperIndependent::getDestination(
            $source,
            $options['destination-folder'],
            $options['destination-extension'],
            Paths::getWebPExpressContentDirAbs(),
            Paths::getUploadDirAbs()
        );
        $result = ConvertHelperIndependent::convert($source, $destination, $options);

        //$result['destination'] = $destination;
        if ($result['success']) {
            $result['filesize-original'] = @filesize($source);
            $result['filesize-webp'] = @filesize($destination);
        }
        return $result;
    }
*/

    public static function processAjaxListUnconvertedFiles()
    {
        if (!check_ajax_referer('webpexpress-ajax-list-unconverted-files-nonce', 'nonce', false)) {
            wp_send_json_error('The security nonce has expired. You need to reload the settings page (press F5) and try again)');
            wp_die();
        }

        $config = Config::loadConfigAndFix();
        $arr = self::getList($config);

        // We use "wp_json_encode" rather than "json_encode" because it handles problems if there is non UTF-8 characters
        // There should be none, as we have taken our measures, but no harm in taking extra precautions
        $json = wp_json_encode($arr, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            // TODO: error handling
        } else {
          // JSON is generated via wp_json_encode(), which guarantees valid JSON encoding.
          // Escaping would corrupt the output.        
          echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        wp_die();
    }

    // ---------------------------------------------------------------------
    // Bulk job endpoint (paginated, resumable Bulk Convert / Bulk Reconvert)
    // ---------------------------------------------------------------------

    /**
     * Handle one command of the bulk job AJAX endpoint.
     *
     * Commands: status | start | tick | pause | resume | stop | reset
     */
    public static function processAjaxJob()
    {
        if (!check_ajax_referer('webpexpress-ajax-bulk-job-nonce', 'nonce', false)) {
            wp_send_json_error([
                'message' => 'The security nonce has expired. Reload the settings page and try again.',
                'fatal' => true,
            ]);
        }

        $command = isset($_POST['command']) ? sanitize_text_field($_POST['command']) : '';
        $nonce = wp_create_nonce('webpexpress-ajax-bulk-job-nonce');

        if ($command === 'status') {
            $job = BulkConvertJob::load();
            wp_send_json_success([
                'job' => is_null($job) ? null : BulkConvertJob::publicState($job),
                'nonce' => $nonce,
            ]);
        }

        if ($command === 'reset') {
            BulkConvertJob::delete();
            wp_send_json_success(['job' => null, 'nonce' => $nonce]);
        }

        if ($command === 'start') {
            $mode = isset($_POST['mode']) ? sanitize_text_field($_POST['mode']) : 'convert';
            $config = Config::loadConfigAndFix();
            $imageTypes = isset($_POST['imageTypes'])
                ? (int) $_POST['imageTypes']
                : (isset($config['image-types']) ? $config['image-types'] : 3);
            $job = BulkConvertJob::create(
                $mode,
                $imageTypes,
                self::getJobConfigHash($config, $mode, $imageTypes)
            );
            BulkConvertJob::save($job);
            wp_send_json_success([
                'job' => BulkConvertJob::publicState($job),
                'nonce' => $nonce,
            ]);
        }

        // Everything below needs an existing job.
        $job = BulkConvertJob::load();
        if (is_null($job)) {
            wp_send_json_error(['message' => 'No bulk conversion job was found.', 'fatal' => true]);
        }

        if (in_array($command, ['pause', 'resume', 'stop'], true)) {
            if ($command === 'pause') {
                $job['status'] = 'paused';
            } elseif ($command === 'resume') {
                $job['status'] = 'running';
            } else {
                $job['status'] = 'stopped';
            }
            BulkConvertJob::save($job);
            wp_send_json_success([
                'job' => BulkConvertJob::publicState($job),
                'nonce' => $nonce,
            ]);
        }

        if ($command !== 'tick') {
            wp_send_json_error(['message' => 'Unknown command.']);
        }

        if ($job['status'] !== 'running') {
            wp_send_json_success([
                'job' => BulkConvertJob::publicState($job),
                'results' => [],
                'nonce' => $nonce,
            ]);
        }

        if (!self::acquireJobLock()) {
            wp_send_json_error([
                'message' => 'Another bulk conversion request is still running.',
                'busy' => true,
            ]);
        }

        $config = Config::loadConfigAndFix();
        if (self::getJobConfigHash($config, $job['mode'], $job['imageTypes']) !== $job['configHash']) {
            self::releaseJobLock();
            wp_send_json_error([
                'message' => 'The settings changed since this job started. Start over to use the new settings.',
                'fatal' => true,
                'restart' => true,
            ]);
        }

        $deadline = microtime(true) + self::BULK_TICK_TIME_BUDGET;
        try {
            $results = self::runBulkTick($job, $config, $deadline);

            // A pause, stop or reset may have happened while this tick ran.
            // Do not overwrite a newer status, and do not resurrect a job that
            // was discarded (start over).
            $latest = BulkConvertJob::load();
            if (is_null($latest) || $latest['id'] !== $job['id']) {
                self::releaseJobLock();
                wp_send_json_success([
                    'job' => is_null($latest) ? null : BulkConvertJob::publicState($latest),
                    'results' => $results,
                    'nonce' => $nonce,
                    'stale' => true,
                ]);
            }
            if (in_array($latest['status'], ['paused', 'stopped'], true)) {
                $job['status'] = $latest['status'];
            }

            BulkConvertJob::save($job);
            self::releaseJobLock();
        } catch (\Exception $e) {
            BulkConvertJob::save($job);
            self::releaseJobLock();
            wp_send_json_error([
                'message' => 'The bulk conversion request failed: ' . $e->getMessage(),
                'fatal' => true,
            ]);
        }

        wp_send_json_success([
            'job' => BulkConvertJob::publicState($job),
            'results' => $results,
            'nonce' => $nonce,
        ]);
    }

    /**
     * Run one bounded piece of the job: scan a batch, convert from it until
     * the deadline, and update the job in place.
     *
     * @return array  Per-file results for the UI log
     */
    private static function runBulkTick(&$job, $config, $deadline)
    {
        $listOptions = self::defaultListOptions($config);
        $listOptions['filter']['image-types'] = $job['imageTypes'];

        $convertOptions = $listOptions;
        $convertOptions['filter']['only-converted'] = false;
        $convertOptions['filter']['only-unconverted'] = ($job['mode'] === 'convert');

        $roots = [];
        foreach (Paths::filterOutSubRoots($config['scope']) as $rootId) {
            $roots[] = [
                'groupName' => $rootId,
                'root' => Paths::getAbsDirById($rootId),
            ];
        }

        $convertFile = function ($file, $mode) use ($config) {
            if ($mode === 'reconvert') {
                return self::convertForReconvert($file, $config);
            }
            return Convert::convertFile($file['source'], $config);
        };

        return self::runConversionLoop($job, $roots, $convertOptions, $deadline, $convertFile);
    }

    /**
     * The bounded scan-and-convert loop, with the conversion injected so it
     * can be tested without WordPress.
     *
     * @param array    $job          Job state, modified in place
     * @param array    $roots        [['groupName' => ..., 'root' => absolute path]]
     * @param array    $listOptions  Scanner options (filters already set)
     * @param float    $deadline     microtime(true) deadline
     * @param callable $convertFile  function ($file, $mode) returning a conversion result
     * @return array   Per-file results for the UI log
     */
    public static function runConversionLoop(&$job, $roots, $listOptions, $deadline, $convertFile)
    {
        $results = [];
        $failedSources = BulkConvertJob::getFailedSources($job);
        $conversions = 0;

        while ((microtime(true) < $deadline) && ($conversions < self::BULK_MAX_CONVERSIONS_PER_TICK)) {
            // A tick can outlive the lock's stale threshold on slow images.
            self::refreshJobLock();

            if (is_null($job['pending'])) {
                $scan = BulkConvertScanner::scan(
                    $roots,
                    $listOptions,
                    $job['cursor'],
                    self::BULK_SCAN_MAX_FILES,
                    self::BULK_SCAN_MAX_ENTRIES
                );
                BulkConvertJob::addToLibrary($job, $scan['stats']);

                $files = [];
                foreach ($scan['files'] as $file) {
                    if (isset($failedSources[$file['source']])) {
                        $job['counters']['skipped']++;
                        continue;
                    }
                    $file['display'] = Utf8Util::toValidUtf8($file['relative']);
                    $files[] = $file;
                }

                if (count($files) == 0) {
                    $job['cursor'] = $scan['cursor'];
                    if ($scan['done']) {
                        $job['status'] = 'done';
                        break;
                    }
                    continue;
                }

                $job['counters']['found'] += count($files);
                $job['pending'] = [
                    'files' => $files,
                    'scanCursor' => $scan['cursor'],
                    'next' => 0,
                    'scanDone' => $scan['done'],
                ];
            }

            $file = $job['pending']['files'][$job['pending']['next']];

            try {
                $result = call_user_func($convertFile, $file, $job['mode']);
            } catch (\Exception $e) {
                $result = ['success' => false, 'msg' => $e->getMessage()];
            }

            BulkConvertJob::recordConversion($job, $file, $result);
            $results[] = self::publicConversionResult($file, $result);
            $conversions++;

            $job['pending']['next']++;
            if ($job['pending']['next'] >= count($job['pending']['files'])) {
                $scanDone = $job['pending']['scanDone'];
                $job['cursor'] = $job['pending']['scanCursor'];
                $job['pending'] = null;
                if ($scanDone) {
                    $job['status'] = 'done';
                    break;
                }
            }
        }

        return $results;
    }

    /**
     * Reconvert one file without losing the existing webp if it fails.
     *
     * webp-convert removes an existing destination before converting, so a
     * direct reconversion would leave nothing behind on failure. Convert to a
     * temporary file next to the destination and replace it only on success.
     */
    private static function convertForReconvert($file, $config)
    {
        $destination = $file['destination'];
        $tempDestination = $destination . '.tmp-' . uniqid() . '.webp';

        try {
            $result = Convert::convertFile($file['source'], $config, null, null, $tempDestination);
        } catch (\Exception $e) {
            @unlink($tempDestination);
            return ['success' => false, 'msg' => $e->getMessage()];
        }

        if (empty($result['success'])) {
            @unlink($tempDestination);
            return $result;
        }

        if (!BulkConvertJob::replaceConvertedFile($tempDestination, $destination)) {
            @unlink($tempDestination);
            return [
                'success' => false,
                'msg' => 'The new webp was created but could not replace the existing file.',
            ];
        }

        $result['destination-path'] = $destination;
        return $result;
    }

    /**
     * One conversion result, JSON-safe (no raw source path).
     */
    private static function publicConversionResult($file, $result)
    {
        $success = !empty($result['success']);
        $message = '';
        if (!$success) {
            $message = (
                isset($result['msg']) && is_string($result['msg']) && $result['msg'] !== ''
                    ? $result['msg']
                    : 'The conversion failed without a message.'
            );
        }

        return [
            'file' => Utf8Util::toValidUtf8(isset($file['display']) ? $file['display'] : ''),
            'group' => Utf8Util::toValidUtf8(isset($file['groupName']) ? $file['groupName'] : ''),
            'success' => $success,
            'message' => Utf8Util::toValidUtf8($message),
            'original' => isset($result['filesize-original']) ? (int) $result['filesize-original'] : 0,
            'webp' => isset($result['filesize-webp']) ? (int) $result['filesize-webp'] : 0,
        ];
    }

    /**
     * Fingerprint of everything a job depends on. A settings change stops the
     * old job instead of mixing two configurations.
     */
    private static function getJobConfigHash($config, $mode, $imageTypes)
    {
        return md5(serialize([$config, BulkConvertJob::sanitizeMode($mode), BulkConvertJob::sanitizeImageTypes($imageTypes)]));
    }

    private static function acquireJobLock()
    {
        $lockName = BulkConvertJob::LOCK_OPTION_NAME;
        if (add_option($lockName, time(), '', 'no')) {
            return true;
        }

        // Steal a lock left behind by a request that died.
        $lockedAt = (int) get_option($lockName);
        if ($lockedAt > 0 && (time() - $lockedAt) > 90) {
            update_option($lockName, time());
            return true;
        }

        return false;
    }

    private static function releaseJobLock()
    {
        delete_option(BulkConvertJob::LOCK_OPTION_NAME);
    }

    /**
     * Keep the lock timestamp fresh while a long tick is running, so another
     * request does not consider it stale after 90 seconds.
     */
    private static function refreshJobLock()
    {
        if (!function_exists('update_option')) {
            return;
        }
        update_option(BulkConvertJob::LOCK_OPTION_NAME, time());
    }

}
