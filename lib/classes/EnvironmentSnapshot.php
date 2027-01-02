<?php

namespace WebPExpress;

use \WebPExpress\ImageRoot;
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
     * definitions change their storage form (rel-path disappears from the new
     * format, legacy either/or shapes flip) and the destination structure may
     * be flipped as part of the recovery - only the root cause is listed.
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
     * Compare two image-root definition sets.
     *
     * Root ids missing on either side count as changes; per root, the actual
     * location is compared through ImageRoot::locationChanged(), which shares
     * its semantics with the outdated-rules check (#696). New-format
     * definitions carry both abs-path and optional rel-path; legacy
     * either/or definitions are still understood.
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
            if (is_array($def) && isset($def['id'])) {
                $storedById[$def['id']] = $def;
            }
        }

        $changes = [];
        $currentIds = [];
        foreach ($currentDefs as $def) {
            if (!is_array($def) || !isset($def['id'])) {
                continue;
            }
            $id = $def['id'];
            $currentIds[$id] = true;
            if (!isset($storedById[$id])) {
                $changes[] = 'the location of the ' . $id . ' images folder has changed';
                continue;
            }
            $storedDef = $storedById[$id];
            if (ImageRoot::locationChanged($storedDef, $def, $storedDocumentRoot, $currentDocumentRoot)) {
                $changes[] = 'the location of the ' . $id . ' images folder has changed';
            }
        }
        foreach ($storedById as $storedId => $storedDef) {
            if (!isset($currentIds[$storedId])) {
                $changes[] = 'the location of the ' . $storedId . ' images folder has changed';
            }
        }
        return $changes;
    }
}
