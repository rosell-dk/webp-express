<?php

namespace WebPExpress;

use \WebPExpress\PathHelper;
use \WebPExpress\Paths;

/**
 * Captures, stores and compares the environment the runtime config files were
 * built under (#659, #694).
 *
 * The image roots in config.json / wod-options.json and the paths embedded
 * in the .htaccess rules are snapshots from the last generation. The
 * WordPress-side pipeline recomputes its paths and self-heals, but the
 * visitor-facing runtime (webp-on-demand / webp-realizer) deliberately
 * works from the snapshot. This class owns the snapshot data and the pure
 * comparison; drift recovery orchestration lives in EnvironmentCheck.
 *
 * The comparison itself (compareSnapshots) is deliberately pure - no
 * WordPress access, no filesystem - so it is unit-testable. The
 * WordPress-facing gatherers around it are thin.
 */
class EnvironmentSnapshot
{
    /**
     * The current environment snapshot.
     *
     * Describes the environment as it is now. The same values are captured
     * (together with the capability test results) into the runtime-config
     * foundation only when both runtime config files are rebuilt (#694).
     *
     * @return  array
     */
    public static function getEnvironmentSnapshot() {
        return [
            'doc-root-available' => PathHelper::isDocRootAvailable(),
            'doc-root-resolvable' => PathHelper::isDocRootAvailableAndResolvable(),
            'doc-root-usable-for-structuring' => Paths::canUseDocRootForRelPaths(),
            'image-roots' => Paths::getImageRootsDef(),
            'document-root' => (PathHelper::isDocRootAvailable() ? $_SERVER['DOCUMENT_ROOT'] : null),
            RuntimeConfigFoundation::WOD_URL_PATH_KEY => Paths::getWodUrlPath(),
        ];
    }

    /**
     * The stored generation snapshot, read tolerantly.
     *
     * Primary store is the runtime-config foundation site option (#694).
     * For backwards compatibility legacy placements carried by the given
     * config are honoured too: the "environment-when-config-was-saved"
     * group, the config top-level entries (#665) and the runtime-config
     * foundation fields - configs the migration has not reached yet, and
     * fabricated configs in tests.
     *
     * @param  array|null  $config  Loaded config (optional)
     *
     * @return  array|false   False if there is no snapshot at all
     *                       (it predates the feature - nothing to compare)
     */
    public static function getStoredSnapshot($config = null) {
        $stored = RuntimeConfigFoundation::getStoredFoundation($config);
        if ($stored === false) {
            return false;
        }
        $hasEnvironmentData = false;
        $keys = [
            'doc-root-available',
            'doc-root-resolvable',
            'doc-root-usable-for-structuring',
            'document-root',
            RuntimeConfigFoundation::IMAGE_ROOTS_KEY,
        ];
        foreach ($keys as $key) {
            if (array_key_exists($key, $stored)) {
                $hasEnvironmentData = true;
                break;
            }
        }
        return $hasEnvironmentData ? $stored : false;
    }

    /**
     * Compare a stored save-time snapshot with the current environment.
     * Pure - no WordPress access, no filesystem.
     *
     * The changes are reported as short human-readable phrases (they end up
     * in an admin notice), and consequences are not reported as changes of
     * their own: when the document root availability flips, the image-root
     * definitions change their storage form (rel-path <-> abs-path) and the
     * destination structure may be flipped as part of the recovery - only the
     * root cause is listed.
     *
     * @param  array  $stored    The stored snapshot (see getStoredSnapshot())
     * @param  array  $current    The current snapshot (see getEnvironmentSnapshot())
     *
     * @return  array   ['drift' => bool, 'changes' => string[]]
     */
    public static function compareSnapshots($stored, $current) {
        $changes = [];

        // The three doc-root flags collapse into one phrase - they all say
        // the same thing: the document root stopped or started cooperating.
        $flagsChanged = false;
        $flagKeys = ['doc-root-available', 'doc-root-resolvable', 'doc-root-usable-for-structuring'];
        foreach ($flagKeys as $key) {
            if (isset($stored[$key]) && isset($current[$key]) && ($stored[$key] !== $current[$key])) {
                $flagsChanged = true;
            }
        }
        if ($flagsChanged) {
            if (isset($current['doc-root-available']) && isset($current['doc-root-resolvable']) &&
                $current['doc-root-available'] && $current['doc-root-resolvable']) {
                $changes[] = 'the document root became usable';
            } else {
                $changes[] = 'the document root is no longer usable';
            }
        }

        if (isset($stored['document-root']) && isset($current['document-root'])) {
            if ($stored['document-root'] !== $current['document-root']) {
                $changes[] = 'the document root has changed (was the site moved?)';
            }
        }

        if (isset($stored['image-roots']) && isset($current['image-roots'])) {
            $changes = array_merge(
                $changes,
                self::compareImageRootDefs(
                    $stored['image-roots'],
                    $current['image-roots'],
                    isset($stored['document-root']) ? $stored['document-root'] : null,
                    isset($current['document-root']) ? $current['document-root'] : null
                )
            );
        }

        return [
            'drift' => (count($changes) > 0),
            'changes' => $changes,
        ];
    }

    /**
     * Compare two image-root definitions (arrays of assoc arrays with "id" and
     * either "rel-path" or "abs-path"). Root ids missing on either side count
     * as changes; per root, the actual LOCATION is compared, independent of
     * the storage form - when the shape flipped (rel-path <-> abs-path, which
     * happens when the document root availability changes), the rel-path is
     * resolved against the document root that was current at the time.
     *
     * @param  array         $storedDefs
     * @param  array         $currentDefs
     * @param  string|null   $storedDocumentRoot   The document root at save time
     * @param  string|null   $currentDocumentRoot  The current document root
     *
     * @return  array   Change phrases ("the location of the <id> images folder has changed")
     */
    private static function compareImageRootDefs($storedDefs, $currentDefs, $storedDocumentRoot, $currentDocumentRoot) {
        if (!is_array($storedDefs) || !is_array($currentDefs)) {
            return ['the image root definitions have changed'];
        }

        $storedById = [];
        foreach ($storedDefs as $def) {
            if (isset($def['id'])) {
                $storedById[$def['id']] = $def;
            }
        }

        $changes = [];
        foreach ($currentDefs as $def) {
            if (!isset($def['id'])) {
                continue;
            }
            $id = $def['id'];
            if (!isset($storedById[$id])) {
                $changes[] = 'the location of the ' . $id . ' images folder has changed';
                continue;
            }
            $storedDef = $storedById[$id];
            if (self::imageRootDefChanged($storedDef, $def, $storedDocumentRoot, $currentDocumentRoot)) {
                $changes[] = 'the location of the ' . $id . ' images folder has changed';
            }
        }
        return $changes;
    }

    /**
     * Has the actual location of a single image root changed?
     *
     * A rel-path <-> abs-path form flip of the same location is not reported
     * as a separate location change: it is a consequence of the document
     * root availability changing, which compareSnapshots() already reports
     * as the root cause. That root cause still makes 'drift' true and
     * triggers regeneration. Regeneration is still needed when rel-path
     * stops being usable (a rel-only definition cannot resolve without
     * DOCUMENT_ROOT); it is the doc-root flag drift that guarantees the
     * recovery runs, not the per-root location list.
     *
     * @param  array         $storedDef
     * @param  array         $currentDef
     * @param  string|null   $storedDocumentRoot
     * @param  string|null   $currentDocumentRoot
     *
     * @return  boolean
     */
    private static function imageRootDefChanged($storedDef, $currentDef, $storedDocumentRoot, $currentDocumentRoot) {
        if (isset($currentDef['rel-path']) && isset($storedDef['rel-path'])) {
            return ($storedDef['rel-path'] !== $currentDef['rel-path']);
        }
        if (isset($currentDef['abs-path']) && isset($storedDef['abs-path'])) {
            return ($storedDef['abs-path'] !== $currentDef['abs-path']);
        }

        // The storage form flipped (rel-path <-> abs-path). Compare the
        // actual locations: resolve the rel-path spelling against the
        // document root that was current when it was stored.
        if (isset($currentDef['abs-path']) && isset($storedDef['rel-path']) && !is_null($storedDocumentRoot)) {
            $storedAbs = PathHelper::relPathToAbsPath($storedDef['rel-path'], $storedDocumentRoot);
            return ($storedAbs !== $currentDef['abs-path']);
        }
        if (isset($currentDef['rel-path']) && isset($storedDef['abs-path']) && !is_null($currentDocumentRoot)) {
            $currentAbs = PathHelper::relPathToAbsPath($currentDef['rel-path'], $currentDocumentRoot);
            return ($storedDef['abs-path'] !== $currentAbs);
        }

        // not comparable - count it as changed (fail safe)
        return true;
    }
}
