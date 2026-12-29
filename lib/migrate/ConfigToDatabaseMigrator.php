<?php

namespace WebPExpress\Migrations;

use \WebPExpress\Config;
use \WebPExpress\DismissableGlobalMessages;
use \WebPExpress\EnvironmentCheck;
use \WebPExpress\FileHelper;
use \WebPExpress\Paths;

/**
 * One-time migration of the main configuration from the legacy
 * (randomized) config file to the "webp-express-config" site option
 * (#283, #683).
 *
 * This runs before the numbered migration steps in
 * lib/migrate/migrate.php, so that every migration that touches the
 * config - regardless of the version the site upgrades from - works
 * on the database copy. It is deliberately idempotent: when the
 * database already holds a config (fresh install that saved already,
 * an earlier migration step that saved, or a repeat run), nothing
 * happens.
 *
 * The legacy file is deliberately left in place: it is the dormant
 * fallback for a downgrade to 0.25.x. A later migration removes it
 * once database storage has proven itself.
 */
class ConfigToDatabaseMigrator
{
    /**
     * Copy the legacy file config into the database, unless the
     * database already holds one. Values are preserved verbatim,
     * with the legacy snapshot placements normalized into the
     * environment group (moved, not re-stamped - the stored snapshots
     * must keep describing the actual last save, so that the
     * platform-change check can still detect pre-update drift).
     *
     * @return boolean  Whether the migration completed (config stored,
     *                  and any legacy snapshot extracted)
     */
    public static function ensureConfigMigratedToDatabase()
    {
        // The wod-options file stays a live file under a randomized
        // name (#683), so a pre-CVE-2025-11379 install still carrying
        // the predictable name gets it renamed here - even when the
        // main config is already in the database. The config file
        // itself is only read (below, randomized name first, then the
        // predictable one): it is copied into the database and drained
        // of purpose, so renaming it would be churn.
        if (!self::migrateWodOptionsFileIfNeeded()) {
            DismissableGlobalMessages::addDismissableMessage('0.25.10/failed-renaming-config-file');
        }

        $databaseConfig = Config::loadConfigFromDatabase();
        if ($databaseConfig !== false) {
            // Already migrated. Still extract a snapshot that a
            // previous version of this migrator stored inside the
            // config, so the separation (#684) converges idempotently.
            if (!self::extractSnapshotToOption($databaseConfig)) {
                return false;
            }
            return Config::saveConfigToDatabase($databaseConfig);
        }

        $configFile = Paths::getConfigFileName();
        if (!file_exists($configFile)) {
            $configFile = Paths::getOldConfigFileName();
        }
        if (!file_exists($configFile)) {
            return false;
        }
        $config = FileHelper::loadJSONOptions($configFile);
        if (!is_array($config)) {
            // Corrupt or unreadable - leave it alone here. The regular
            // load-and-fix paths already handle that case elsewhere.
            return false;
        }
        $config = self::moveLegacySnapshotKeysToEnvironmentGroup($config);
        $snapshotExtracted = self::extractSnapshotToOption($config);
        $configSaved = Config::saveConfigToDatabase($config);
        return $configSaved && $snapshotExtracted;
    }

    /**
     * Move the environment snapshot out of the given config into its
     * dedicated site option (#684), preserving the stored values
     * verbatim (moved, not re-stamped - drift detection must keep
     * comparing against when the files were actually written).
     * No-op when the config carries no snapshot.
     *
     * The snapshot group is only removed from the config after the
     * site-option write succeeded, so a failed write never loses it.
     *
     * @param  array  $config   Taken by reference; the snapshot group
     *                          is removed from it when present and saved
     *
     * @return boolean  True when there was no snapshot or it was saved
     */
    private static function extractSnapshotToOption(&$config)
    {
        if (!isset($config['environment-when-config-was-saved']) || !is_array($config['environment-when-config-was-saved']) || count($config['environment-when-config-was-saved']) === 0) {
            return true;
        }
        $snapshot = $config['environment-when-config-was-saved'];
        if (!EnvironmentCheck::saveEnvironmentSnapshot($snapshot)) {
            return false;
        }
        unset($config['environment-when-config-was-saved']);
        return true;
    }

    /**
     * Rename the wod-options file from the predictable name to the
     * randomized one, if needed (CVE-2025-11379, #683), and delete a
     * predictable leftover when the randomized file already exists.
     *
     * Unlike the config file, the wod-options file remains live after
     * this migration, so it keeps its randomized name. Idempotent.
     *
     * @return boolean  True when there is nothing (left) to rename, or
     *                  the rename succeeded; false when it failed
     */
    public static function migrateWodOptionsFileIfNeeded()
    {
        $oldWodFile = Paths::getOldWodOptionsFileName();
        if (!file_exists($oldWodFile)) {
            return true;
        }
        $newWodFile = Paths::getWodOptionsFileName();
        if (file_exists($newWodFile)) {
            return @unlink($oldWodFile);
        }
        if (@rename($oldWodFile, $newWodFile)) {
            return true;
        }
        if (@copy($oldWodFile, $newWodFile)) {
            return @unlink($oldWodFile);
        }
        return false;
    }

    /**
     * Move the legacy top-level snapshot entries ("document-root" and
     * "paths-used-in-htaccess") into the
     * "environment-when-config-was-saved" group, where they belong next
     * to the other save-time environment values (#665).
     *
     * The values are moved, not re-stamped: the stored snapshots must
     * keep describing the actual last save, so that the platform-change
     * check (#659) can still detect drift that happened before this
     * update. When the group already carries an entry (a non-null one),
     * it wins and the legacy top-level entry is dropped. Idempotent,
     * and a no-op when the config is already in the new placement.
     *
     * @param  array  $config   Loaded config (raw, as stored)
     *
     * @return array   The config with the legacy placements eliminated
     */
    public static function moveLegacySnapshotKeysToEnvironmentGroup($config)
    {
        if (!is_array($config)) {
            return $config;
        }
        foreach (['document-root', 'paths-used-in-htaccess'] as $key) {
            if (!array_key_exists($key, $config)) {
                continue;
            }
            if (!isset($config['environment-when-config-was-saved']) || !is_array($config['environment-when-config-was-saved'])) {
                $config['environment-when-config-was-saved'] = [];
            }
            if (!isset($config['environment-when-config-was-saved'][$key])) {
                $config['environment-when-config-was-saved'][$key] = $config[$key];
            }
            unset($config[$key]);
        }
        return $config;
    }
}
