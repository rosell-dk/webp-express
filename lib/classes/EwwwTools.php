<?php

namespace WebPExpress;

// This class is also used by WebPOnDemand / WebPRealizer, which do not load
// WordPress. The flag-planting methods must therefore NOT rely on WordPress
// functions. processFlagIfExists() is only hooked into WordPress requests.
class EwwwTools
{
    const FLAG_FILENAME = 'ewww-non-functional-api-keys.flag';

    /**
     *  Normalize a list of api keys (drop empty/non-string values and duplicates).
     *
     *  @return  array
     */
    private static function normalizeApiKeys($apiKeys)
    {
        if (!is_array($apiKeys)) {
            if (is_string($apiKeys)) {
                $apiKeys = [$apiKeys];
            } else {
                return [];
            }
        }
        $normalized = [];
        foreach ($apiKeys as $apiKey) {
            if (is_string($apiKey) && ($apiKey !== '') && !in_array($apiKey, $normalized, true)) {
                $normalized[] = $apiKey;
            }
        }
        return $normalized;
    }

    /**
     *  Get the path to the non-functional Ewww api keys flag.
     *
     *  @param  string  $contentDir  The WebP Express content dir (wp-content/webp-express)
     */
    public static function getFlagFileName($contentDir)
    {
        return rtrim($contentDir, '/\\') . '/' . self::FLAG_FILENAME;
    }

    /**
     *  Mark ewww api keys as non functional by planting a flag in the
     *  WebP Express content dir (#686).
     *
     *  This is safe to call from the standalone conversion scripts: it only
     *  touches the flag file. The flag is consumed by the WordPress side
     *  (processFlagIfExists()), which updates the database-backed config.
     *
     *  Keys are merged with an existing flag, so concurrent failures do not
     *  lose keys (and requests that fail with the same key only rewrite the
     *  same small file).
     *
     *  @return  boolean  If it went well.
     */
    public static function markApiKeysAsNonFunctional($apiKeysToMarkAsNonFunctional, $contentDir)
    {
        $keys = self::normalizeApiKeys($apiKeysToMarkAsNonFunctional);
        if (count($keys) == 0) {
            return false;
        }

        $flagFile = self::getFlagFileName($contentDir);
        $existing = [];
        if (@file_exists($flagFile)) {
            $raw = @file_get_contents($flagFile);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                $existing = self::normalizeApiKeys($decoded);
            }
        }

        $merged = self::normalizeApiKeys(array_merge($existing, $keys));
        $encoded = json_encode($merged);
        if ($encoded === false) {
            return false;
        }
        return (@file_put_contents($flagFile, $encoded, LOCK_EX) !== false);
    }

    /**
     *  Apply non-functional api keys to a config array (pure - no IO).
     *
     *  The affected keys are recorded on the ewww converter. If the
     *  configured primary key is one of them, the converter switches to
     *  api-key-2 when that key is usable, otherwise it is deactivated.
     *
     *  A key that is not the configured primary key is only recorded. This
     *  matters because the flag is processed asynchronously: a stale flag
     *  must not rotate or disable a key the admin has already replaced.
     *
     *  @return  array  The modified config (or the input unchanged when
     *                  there is nothing to do).
     */
    public static function markApiKeysAsNonFunctionalInConfig($config, $apiKeysToMarkAsNonFunctional)
    {
        $keys = self::normalizeApiKeys($apiKeysToMarkAsNonFunctional);
        if (
            count($keys) == 0 ||
            !is_array($config) ||
            !isset($config['converters']) ||
            !is_array($config['converters'])
        ) {
            return $config;
        }

        foreach ($config['converters'] as &$c) {
            if (!isset($c['converter']) || ($c['converter'] != 'ewww')) {
                continue;
            }
            if (!isset($c['options']) || !is_array($c['options'])) {
                $c['options'] = [];
            }

            $nonFunctional = isset($c['non-functional-api-keys'])
                ? self::normalizeApiKeys($c['non-functional-api-keys'])
                : [];
            $merged = self::normalizeApiKeys(array_merge($nonFunctional, $keys));
            if (!isset($c['non-functional-api-keys']) || ($merged !== $nonFunctional)) {
                $c['non-functional-api-keys'] = $merged;
            }

            $primaryKey = isset($c['options']['api-key']) ? $c['options']['api-key'] : '';
            if (!is_string($primaryKey) || !in_array($primaryKey, $merged, true)) {
                // The configured key is not known to be non-functional.
                // Keep the recorded keys, but do not rotate/deactivate.
                continue;
            }

            $backupKey = isset($c['options']['api-key-2']) ? $c['options']['api-key-2'] : '';
            $haveUsableBackup = (
                is_string($backupKey) &&
                ($backupKey !== '') &&
                !in_array($backupKey, $merged, true)
            );

            if ($haveUsableBackup) {
                $c['options']['api-key'] = $backupKey;
                $c['options']['api-key-2'] = $primaryKey;
            } else {
                // No usable backup key: deactivate the converter.
                $c['deactivated'] = true;
                $c['working'] = false;
            }
        }
        unset($c);

        return $config;
    }

    /**
     *  Consume the flag and update the stored configuration (WordPress side).
     *
     *  Hooked to WordPress "init" so failures discovered by the standalone
     *  conversion scripts are applied on the next page view (no admin login
     *  needed). The generated wod-options file is refreshed/removed through
     *  the normal config save funnel.
     *
     *  @param  string|null  $contentDir  The WebP Express content dir.
     *                                    Defaults to Paths::getWebPExpressContentDirAbs().
     *
     *  @return  boolean  True when a flag was consumed and the config saved;
     *                    false when there was nothing to do (or saving failed).
     */
    public static function processFlagIfExists($contentDir = null)
    {
        if (is_null($contentDir)) {
            $contentDir = Paths::getWebPExpressContentDirAbs();
        }
        $flagFile = self::getFlagFileName($contentDir);
        if (!@file_exists($flagFile)) {
            return false;
        }

        $raw = @file_get_contents($flagFile);
        $decoded = ($raw === false) ? null : json_decode($raw, true);
        $keys = self::normalizeApiKeys($decoded);
        if (count($keys) == 0) {
            // Corrupt/empty flag: clear it rather than retrying forever.
            @unlink($flagFile);
            return false;
        }

        if (!Config::hasStoredConfig()) {
            @unlink($flagFile);
            return false;
        }
        $config = Config::loadConfigAndFix(false);
        $updated = self::markApiKeysAsNonFunctionalInConfig($config, $keys);
        if ($updated === $config) {
            // Ewww was removed, or the flagged key is no longer the
            // configured key: nothing to save.
            @unlink($flagFile);
            return false;
        }

        $saved = Config::saveConfigurationAndWodOptions($updated);
        if ($saved) {
            @unlink($flagFile);
        }
        return $saved;
    }
}
