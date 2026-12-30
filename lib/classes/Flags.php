<?php

namespace WebPExpress;

/**
 * Empty marker-file flags planted by the standalone conversion scripts
 * (WebPOnDemand / WebPRealizer) and consumed on the WordPress side (#687).
 *
 * A flag is an empty file named "<name>.flag" inside a "flags" folder in
 * the WebP Express content dir. Planting is just creating an empty file:
 * no locks, no JSON, no read-modify-write. If planting fails for any
 * reason, it fails silently and image delivery is unaffected.
 *
 * All flag processing on the WordPress side is dispatched from a single
 * "init" hook (processIfAny()), which first checks whether the flags
 * folder contains any flag files. Recovery classes are only loaded when
 * their flag is actually present.
 *
 * IMPORTANT: webp-express.php has a fast path (webp_express_process_flags_if_any)
 * that checks "<WP_CONTENT_DIR>/webp-express/flags/*.flag" directly without
 * loading this class. If the folder location, name or extension changes,
 * update webp-express.php as well.
 */
class Flags
{
    const DIRNAME = 'flags';
    const EXTENSION = '.flag';

    const PLATFORM_CHANGE = 'platform-change';
    const EWWW_FAILED = 'ewww-failed';
    const CONVERSION_FAILURE = 'conversion-failure';

    public static function getFlagsDir($contentDir)
    {
        return rtrim($contentDir, '/\\') . '/' . self::DIRNAME;
    }

    private static function isValidName($name)
    {
        return is_string($name) && (preg_match('/^[a-z0-9-]+$/', $name) === 1);
    }

    /**
     * @return string|false
     */
    public static function getFlagFileName($name, $contentDir)
    {
        if (!self::isValidName($name)) {
            return false;
        }
        return self::getFlagsDir($contentDir) . '/' . $name . self::EXTENSION;
    }

    public static function exists($name, $contentDir)
    {
        $flagFile = self::getFlagFileName($name, $contentDir);
        return ($flagFile !== false) && @file_exists($flagFile);
    }

    /**
     * Plant a flag by creating an empty marker file.
     *
     * Idempotent and safe to call from the standalone scripts: it only
     * uses plain PHP file functions and ignores failures.
     *
     * @return boolean
     */
    public static function plant($name, $contentDir)
    {
        $flagFile = self::getFlagFileName($name, $contentDir);
        if ($flagFile === false) {
            return false;
        }
        if (@file_exists($flagFile)) {
            return true;
        }
        $flagsDir = self::getFlagsDir($contentDir);
        if (!@is_dir($flagsDir)) {
            if (!@mkdir($flagsDir, 0775, true) && !@is_dir($flagsDir)) {
                return false;
            }
        }
        return (@file_put_contents($flagFile, '') !== false);
    }

    /**
     * Remove a flag.
     *
     * @return boolean  True when the flag is gone
     */
    public static function clear($name, $contentDir)
    {
        $flagFile = self::getFlagFileName($name, $contentDir);
        if ($flagFile === false) {
            return false;
        }
        if (!@file_exists($flagFile)) {
            return true;
        }
        return @unlink($flagFile);
    }

    /**
     * Clear a flag and return whether it was present.
     *
     * @return boolean
     */
    public static function take($name, $contentDir)
    {
        $flagFile = self::getFlagFileName($name, $contentDir);
        if ($flagFile === false) {
            return false;
        }
        if (!@file_exists($flagFile)) {
            return false;
        }
        @unlink($flagFile);
        return true;
    }

    /**
     * Names of all flags currently present.
     *
     * Uses a glob for "*.flag" so other files (for example an index.php
     * guard) do not make the folder look non-empty.
     *
     * @return array
     */
    public static function getPresent($contentDir)
    {
        $flagsDir = self::getFlagsDir($contentDir);
        if (!@is_dir($flagsDir)) {
            return [];
        }
        $files = @glob($flagsDir . '/*' . self::EXTENSION);
        if (!is_array($files)) {
            return [];
        }
        $names = [];
        foreach ($files as $file) {
            if (!@is_file($file)) {
                continue;
            }
            $name = basename($file, self::EXTENSION);
            if (self::isValidName($name)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    public static function hasAny($contentDir)
    {
        return (count(self::getPresent($contentDir)) > 0);
    }

    /**
     * Single WordPress-side flag hook (init).
     *
     * Minimal on ordinary requests: one directory check/glob; recovery
     * classes are only referenced for flags that are actually present.
     *
     * @param  string|null  $contentDir  Injectable for tests
     * @param  array        $services    Injectable probes for tests
     *
     * @return boolean  True when any flag was processed
     */
    public static function processIfAny($contentDir = null, $services = [])
    {
        if (is_null($contentDir)) {
            $contentDir = Paths::getWebPExpressContentDirAbs();
        }
        $present = self::getPresent($contentDir);
        if (count($present) == 0) {
            return false;
        }

        $processed = false;

        if (in_array(self::PLATFORM_CHANGE, $present, true)) {
            if (self::take(self::PLATFORM_CHANGE, $contentDir)) {
                EnvironmentCheck::runCheckAndRecover();
                $processed = true;
            }
        }

        if (
            in_array(self::EWWW_FAILED, $present, true) ||
            in_array(self::CONVERSION_FAILURE, $present, true)
        ) {
            if (ConversionErrorRecovery::processFlagsIfExists($contentDir, $services)) {
                $processed = true;
            }
        }

        return $processed;
    }
}
