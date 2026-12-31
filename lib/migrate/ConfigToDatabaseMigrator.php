<?php

namespace WebPExpress\Migrations;

use \WebPExpress\Config;
use \WebPExpress\DismissableGlobalMessages;
use \WebPExpress\EnvironmentCheck;
use \WebPExpress\HTAccessFoundation;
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
            // Already migrated. Still extract a snapshot or capability test
            // results that a previous version of this migrator/plugin stored
            // inside the config, so the separation (#684) converges
            // idempotently.
            if (!self::extractConfigStateToOptions($databaseConfig)) {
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
        $snapshotExtracted = self::extractConfigStateToOptions($config);
        $configSaved = Config::saveConfigToDatabase($config);
        return $configSaved && $snapshotExtracted;
    }

    /**
     * Move environment state out of the given config into the dedicated
     * environment snapshot site option (#684), preserving the stored values
     * verbatim (moved, not re-stamped - drift detection must keep comparing
     * against when the files were actually written): the legacy
     * "environment-when-config-was-saved" group, the legacy
     * "paths-used-in-htaccess" set (flattened into the snapshot's
     * "wod-url-path" and existing "image-roots") and the legacy capability
     * test results ("base-htaccess-on-these-capability-tests", into their
     * own option since #690). No-op when
     * the config carries none of them and the stored snapshot is already in
     * the current shape.
     *
     * Existing snapshot fields not present in the config are preserved, so
     * extracting one piece never drops another. The legacy placements are
     * only removed from the config after the site-option write succeeded, so
     * a failed write never loses them.
     *
     * @param  array  $config   Taken by reference; extracted entries are
     *                          removed from it when present and saved
     *
     * @return boolean  True when there was nothing to extract or it was saved
     */
    public static function extractConfigStateToOptions(&$config)
    {
        $config = self::moveLegacySnapshotKeysToEnvironmentGroup($config);
        $hasSnapshot = (
            isset($config['environment-when-config-was-saved']) &&
            is_array($config['environment-when-config-was-saved']) &&
            count($config['environment-when-config-was-saved']) > 0
        );
        $hasCapabilityTestsKey = array_key_exists('base-htaccess-on-these-capability-tests', $config);
        $hasCapabilityTests = (
            $hasCapabilityTestsKey &&
            is_array($config['base-htaccess-on-these-capability-tests'])
        );
        if (!$hasSnapshot && !$hasCapabilityTests) {
            // Drop a malformed legacy value as well, so the key never stays
            // in the stored configuration.
            if ($hasCapabilityTestsKey) {
                unset($config['base-htaccess-on-these-capability-tests']);
            }
            return true;
        }

        // Split the legacy group by foundation (#690): the cheap
        // environment baseline (doc-root flags, document-root) goes to the
        // environment option, the .htaccess build inputs (wod-url-path,
        // image-roots) go to the .htaccess foundation. The brief #684
        // placements inside the old snapshot option never shipped, so no
        // already-stored snapshot needs normalizing/migrating.
        $group = $hasSnapshot
            ? self::flattenPathsUsedInEnvironmentGroup($config['environment-when-config-was-saved'])
            : [];

        $existingEnv = EnvironmentCheck::getStoredEnvironmentSnapshot();
        $envSnapshot = ($existingEnv === false) ? [] : $existingEnv;
        foreach (array('doc-root-available', 'doc-root-resolvable', 'doc-root-usable-for-structuring', 'document-root') as $envKey) {
            if (array_key_exists($envKey, $group)) {
                $envSnapshot[$envKey] = $group[$envKey];
            }
        }

        $existingFoundation = HTAccessFoundation::getFoundation();
        $foundation = ($existingFoundation === false) ? [] : $existingFoundation;
        foreach (array(HTAccessFoundation::WOD_URL_PATH_KEY, HTAccessFoundation::IMAGE_ROOTS_KEY) as $foundationKey) {
            if (array_key_exists($foundationKey, $group)) {
                $foundation[$foundationKey] = $group[$foundationKey];
            }
        }
        if ($hasCapabilityTests) {
            $foundation[HTAccessFoundation::CAPABILITY_TESTS_KEY] = $config['base-htaccess-on-these-capability-tests'];
        }

        if (!HTAccessFoundation::saveFoundation($foundation)) {
            return false;
        }
        if (($hasSnapshot || $existingEnv !== false) &&
            !EnvironmentCheck::saveEnvironmentSnapshot($envSnapshot)) {
            return false;
        }
        if ($hasSnapshot) {
            unset($config['environment-when-config-was-saved']);
        }
        unset($config['base-htaccess-on-these-capability-tests']);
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
     * Flatten a legacy "paths-used-in-htaccess" entry inside an environment
     * snapshot/group into the flat snapshot shape (#684): "wod-url-path"
     * becomes a top-level snapshot entry and the image roots already live
     * there as "image-roots". Existing flat values win. Idempotent.
     *
     * @param  array  $group
     * @return array
     */
    private static function flattenPathsUsedInEnvironmentGroup($group)
    {
        if (!is_array($group) || !array_key_exists('paths-used-in-htaccess', $group)) {
            return $group;
        }
        $paths = $group['paths-used-in-htaccess'];
        if (is_array($paths)) {
            if (!isset($group['wod-url-path']) && isset($paths['wod-url-path'])) {
                $group['wod-url-path'] = $paths['wod-url-path'];
            }
            if (!isset($group['image-roots']) && isset($paths['image-roots']) && is_array($paths['image-roots'])) {
                $group['image-roots'] = $paths['image-roots'];
            }
        }
        unset($group['paths-used-in-htaccess']);
        return $group;
    }

    /**
     * Move the legacy top-level snapshot entries ("document-root" and
     * "paths-used-in-htaccess") into the
     * "environment-when-config-was-saved" group, where they belong next
     * to the other save-time environment values (#665), flattening the
     * legacy paths set into "wod-url-path" + "image-roots" (#684).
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
        $hasTopDocumentRoot = array_key_exists('document-root', $config);
        $hasTopPaths = array_key_exists('paths-used-in-htaccess', $config);
        $groupIsArray = (
            isset($config['environment-when-config-was-saved']) &&
            is_array($config['environment-when-config-was-saved'])
        );
        $groupHasPaths = (
            $groupIsArray &&
            array_key_exists('paths-used-in-htaccess', $config['environment-when-config-was-saved'])
        );
        if (!$hasTopDocumentRoot && !$hasTopPaths && !$groupHasPaths) {
            return $config;
        }
        if (!$groupIsArray) {
            $config['environment-when-config-was-saved'] = [];
        }
        if ($hasTopDocumentRoot) {
            if (!isset($config['environment-when-config-was-saved']['document-root'])) {
                $config['environment-when-config-was-saved']['document-root'] = $config['document-root'];
            }
            unset($config['document-root']);
        }
        if ($hasTopPaths) {
            if (!$groupHasPaths) {
                $config['environment-when-config-was-saved']['paths-used-in-htaccess'] = $config['paths-used-in-htaccess'];
            }
            unset($config['paths-used-in-htaccess']);
        }
        $config['environment-when-config-was-saved'] = self::flattenPathsUsedInEnvironmentGroup(
            $config['environment-when-config-was-saved']
        );
        return $config;
    }
}
