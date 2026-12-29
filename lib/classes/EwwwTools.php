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
     *  Hash an api key for storage in the flag file. The keys themselves
     *  must never be written to the (web-accessible) content dir (#686
     *  review): the WordPress side matches the hash against the keys
     *  currently configured, so a stale flag for a replaced key is a no-op.
     */
    private static function hashApiKey($apiKey)
    {
        return hash('sha256', $apiKey);
    }

    private static function normalizeKeyHashes($hashes)
    {
        $normalized = [];
        if (is_array($hashes)) {
            foreach ($hashes as $hash) {
                if (is_string($hash) && preg_match('/^[a-f0-9]{64}$/', $hash) && !in_array($hash, $normalized, true)) {
                    $normalized[] = $hash;
                }
            }
        }
        return $normalized;
    }

    private static function getLockFileName($contentDir)
    {
        return rtrim($contentDir, '/\\') . '/' . self::FLAG_FILENAME . '.lock';
    }

    // Acquire an exclusive lock guarding read-modify-write of the flag.
    // Returns the lock handle, or false when locking is unavailable
    // (callers then proceed unlocked, as before).
    private static function acquireFlagLock($contentDir)
    {
        $handle = @fopen(self::getLockFileName($contentDir), 'c');
        if ($handle === false) {
            return false;
        }
        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            return false;
        }
        return $handle;
    }

    private static function releaseFlagLock($handle)
    {
        if ($handle !== false) {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     *  Mark ewww api keys as non functional by planting a flag in the
     *  WebP Express content dir (#686).
     *
     *  This is safe to call from the standalone conversion scripts: it only
     *  touches the flag file. The flag contains SHA-256 hashes of the keys,
     *  never the keys themselves. It is consumed by the WordPress side
     *  (processFlagIfExists()), which updates the database-backed config.
     *
     *  Hashes are merged with an existing flag under a lock, so concurrent
     *  failures do not lose keys.
     *
     *  @return  boolean  If it went well.
     */
    public static function markApiKeysAsNonFunctional($apiKeysToMarkAsNonFunctional, $contentDir)
    {
        $keys = self::normalizeApiKeys($apiKeysToMarkAsNonFunctional);
        if (count($keys) == 0) {
            return false;
        }
        $hashes = [];
        foreach ($keys as $key) {
            $hashes[] = self::hashApiKey($key);
        }

        $flagFile = self::getFlagFileName($contentDir);
        $lock = self::acquireFlagLock($contentDir);
        try {
            $existing = [];
            if (@file_exists($flagFile)) {
                $raw = @file_get_contents($flagFile);
                if ($raw !== false) {
                    $existing = self::normalizeKeyHashes(json_decode($raw, true));
                }
            }
            $merged = self::normalizeKeyHashes(array_merge($existing, $hashes));
            $encoded = json_encode($merged);
            if ($encoded === false) {
                return false;
            }
            return (@file_put_contents($flagFile, $encoded) !== false);
        } finally {
            self::releaseFlagLock($lock);
        }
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
            if (!is_string($primaryKey) || !in_array($primaryKey, $keys, true)) {
                // The primary key is not one of the keys flagged in this
                // round (it may merely be in the recorded list from an
                // earlier round). Keep the recorded keys, but do not
                // rotate/deactivate on somebody else's flag.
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

        // Hold the flag lock across read → save → unlink, so a key merged
        // by a conversion request meanwhile cannot be lost.
        $lock = self::acquireFlagLock($contentDir);
        try {
            $raw = @file_get_contents($flagFile);
            $decoded = ($raw === false) ? null : json_decode($raw, true);
            $hashes = self::normalizeKeyHashes($decoded);
            if (count($hashes) == 0) {
                // Corrupt/empty flag: clear it rather than retrying forever.
                @unlink($flagFile);
                return false;
            }

            if (!Config::hasStoredConfig()) {
                @unlink($flagFile);
                return false;
            }
            $config = Config::loadConfigAndFix(false);

            // The flag carries only hashes: resolve them against the keys
            // currently configured. Hashes that match nothing are stale
            // (the key was replaced meanwhile) and are ignored.
            $keys = [];
            if (isset($config['converters']) && is_array($config['converters'])) {
                foreach ($config['converters'] as $c) {
                    if (!isset($c['converter']) || ($c['converter'] != 'ewww') || !isset($c['options']) || !is_array($c['options'])) {
                        continue;
                    }
                    foreach (['api-key', 'api-key-2'] as $slot) {
                        $candidate = isset($c['options'][$slot]) ? $c['options'][$slot] : '';
                        if (is_string($candidate) && ($candidate !== '') && in_array(self::hashApiKey($candidate), $hashes, true)) {
                            $keys[] = $candidate;
                        }
                    }
                }
            }
            $keys = self::normalizeApiKeys($keys);
            if (count($keys) == 0) {
                @unlink($flagFile);
                return false;
            }

            $updated = self::markApiKeysAsNonFunctionalInConfig($config, $keys);
            if ($updated === $config) {
                @unlink($flagFile);
                return false;
            }

            $saved = Config::saveConfigurationAndWodOptions($updated);
            if ($saved) {
                @unlink($flagFile);
            }
            return $saved;
        } finally {
            self::releaseFlagLock($lock);
        }
    }
}
