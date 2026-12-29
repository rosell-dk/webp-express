<?php

namespace WebPExpress;

use \WebPExpress\CacheMover;
use \WebPExpress\Config;
use \WebPExpress\DismissableGlobalMessages;
use \WebPExpress\PathHelper;
use \WebPExpress\Paths;

/**
 * Detects changes in the platform configuration since the config was last
 * saved - "image-root drift" - and recovers by regenerating (#659).
 *
 * The image roots in config.json / wod-options.json and the paths embedded
 * in the .htaccess rules are snapshots from the last settings save. The
 * WordPress-side pipeline recomputes its paths and self-heals, but the
 * visitor-facing runtime (webp-on-demand / webp-realizer) deliberately
 * works from the snapshot. This class compares the stored save-time
 * snapshots against the current environment; the daily cron callback
 * (runCheckAndRecover) regenerates config, wod options and .htaccess when
 * they have drifted.
 *
 * The comparison itself (compareSnapshots) is deliberately pure - no
 * WordPress access, no filesystem - so it is unit-testable. The
 * WordPress-facing gatherers around it are thin.
 */
class EnvironmentCheck
{
    /**
     * Key under which the .htaccess capability test results live inside the
     * environment snapshot (#684). They describe the server environment at
     * the time the generated files were last written, just like the rest of
     * the snapshot, so they share its option instead of being part of the
     * main configuration.
     */
    const HTACCESS_RESULTS_KEY = 'htaccess-results';

    /**
     * Key under which the URL path the generated rules point to at save time
     * is stored inside the environment snapshot (#684). It shares the
     * image roots already in the snapshot; there is no separate nested
     * "paths-used-in-htaccess" set anymore.
     */
    const WOD_URL_PATH_KEY = 'wod-url-path';

    /**
     * The current environment snapshot.
     *
     * The snapshot describes the environment as it was when the
     * generated files (.htaccess rules, wod-options) were last written.
     * Config::saveConfiguration() stamps it on every save (the
     * single funnel through which both are regenerated), so that drift
     * can be detected later. It is machine state, not a user setting,
     * so since #684 it lives in its own site option rather than inside
     * the main configuration.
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
            self::WOD_URL_PATH_KEY => Paths::getWodUrlPath(),
        ];
    }

    /**
     * Persist the environment snapshot to its dedicated site option
     * (#684). An unchanged value counts as success: update_site_option()
     * returns false in that case, which is not a failure.
     *
     * @param  array  $snapshot
     *
     * @return boolean
     */
    public static function saveEnvironmentSnapshot($snapshot) {
        $existing = get_site_option('webp-express-environment-snapshot', false);
        if (is_array($existing) && ($existing == $snapshot)) {
            return true;
        }
        return (update_site_option('webp-express-environment-snapshot', $snapshot) !== false);
    }

    /**
     * The stored environment snapshot from its dedicated site option
     * (#684), or false when none has been stored yet.
     *
     * @return  array|false
     */
    public static function getStoredEnvironmentSnapshot() {
        if (!function_exists('get_site_option')) {
            return false;
        }
        $snapshot = get_site_option('webp-express-environment-snapshot', false);
        return is_array($snapshot) ? $snapshot : false;
    }

    /**
     * The stored .htaccess capability test results (#684).
     *
     * Primary store: the "htaccess-results" entry inside the dedicated
     * environment snapshot site option. For backwards compatibility a
     * legacy top-level "base-htaccess-on-these-capability-tests" value
     * carried by the given config is honoured too (configs the migration
     * has not reached yet, and fabricated configs in tests).
     *
     * @param  array|null  $config   Loaded config (optional, legacy fallback)
     *
     * @return  array|false   The stored results, or false when none exist
     */
    public static function getStoredHtaccessResults($config = null)
    {
        $snapshot = self::getStoredEnvironmentSnapshot();
        if ($snapshot !== false && isset($snapshot[self::HTACCESS_RESULTS_KEY]) &&
            is_array($snapshot[self::HTACCESS_RESULTS_KEY])) {
            return $snapshot[self::HTACCESS_RESULTS_KEY];
        }
        if (is_array($config) && isset($config['base-htaccess-on-these-capability-tests']) &&
            is_array($config['base-htaccess-on-these-capability-tests'])) {
            return $config['base-htaccess-on-these-capability-tests'];
        }
        return false;
    }

    /**
     * The stored environment snapshot, read tolerantly.
     *
     * Primary store is the dedicated site option (#684). For backwards
     * compatibility a snapshot carried by the given config is honoured
     * too: inside the "environment-when-config-was-saved" group, or at
     * the config top level for the entries that used to live there
     * (#665) - configs the migration has not reached yet, and fabricated
     * configs in tests.
     *
     * @param  array|null  $config   Loaded config (optional)
     *
     * @return  array|false   False if there is no snapshot at all
     *                       (it predates the feature - nothing to compare)
     */
    public static function getStoredSnapshot($config = null) {
        $stored = self::getStoredEnvironmentSnapshot();
        if ($stored !== false) {
            return $stored;
        }
        if (!is_array($config) || !isset($config['environment-when-config-was-saved']) || !is_array($config['environment-when-config-was-saved'])) {
            return false;
        }
        $stored = $config['environment-when-config-was-saved'];
        if (!isset($stored['document-root']) && isset($config['document-root'])) {
            $stored['document-root'] = $config['document-root'];
        }
        return $stored;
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
     * The storage form is irrelevant: rel-path and abs-path spellings of the
     * same location do not count as a change (a form flip is a consequence of
     * the document root availability changing, not a change of its own).
     *
     * @param  array         $storedDef
     * @param  array         $currentDef
     * @param  string|null   $storedDocumentRoot   The document root at save time
     * @param  string|null   $currentDocumentRoot  The current document root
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

    /**
     * Detect drift between the config's save-time snapshot and the current
     * environment. WordPress context.
     *
     * @param  array  $config   Loaded config
     *
     * @return  array   ['checked' => bool, 'drift' => bool, 'changes' => string[]]
     *                  checked is false when the config predates the
     *                  environment snapshot - nothing to compare.
     */
    public static function detect($config) {
        $stored = self::getStoredSnapshot($config);
        if ($stored === false) {
            return ['checked' => false, 'drift' => false, 'changes' => []];
        }
        $result = self::compareSnapshots($stored, self::getEnvironmentSnapshot());
        $result['checked'] = true;
        return $result;
    }

    /**
     * Pure decision: should the config's destination structure be changed to
     * image-roots as part of a recovery? Only the doc-root -> image-roots
     * direction is ever taken automatically - image-roots works regardless
     * of the document root, while going the other way is an admin decision.
     *
     * @param  array    $config                            The (fixed) config
     * @param  boolean  $canUseDocRootForStructuring       Current value of
     *                                                     Paths::canUseDocRootForStructuringCacheDir()
     *
     * @return  boolean
     */
    public static function shouldFlipToImageRoots($config, $canUseDocRootForStructuring) {
        return (
            isset($config['destination-structure']) &&
            ($config['destination-structure'] == 'doc-root') &&
            !$canUseDocRootForStructuring
        );
    }

    public static function storePlatformChangeEvent($event) {
        return update_site_option('webp-express-platform-change-event', $event);
    }

    public static function getPlatformChangeEvent() {
        return get_site_option('webp-express-platform-change-event', false);
    }

    /**
     * Cron callback (hooked as "webp_express_task_platform_change_check",
     * scheduled daily). Detects drift and recovers by regenerating config,
     * wod options and .htaccess rules - the same code path the migrations
     * use. The save funnel stamps a fresh environment snapshot, so the next
     * check will not fire again.
     *
     * When the document root stopped cooperating, the recovery also persists
     * the effective destination structure ("image-roots") and moves the
     * converted files accordingly (CacheMover, which locates the doc-root
     * cache folders through the save-time definitions).
     *
     * The result is recorded in an option, shown to the admin as a notice
     * (see lib/options/page-messages.php) - success as well as failure.
     */
    public static function runCheckAndRecover() {
        // No multisite exclusion (#666): the destination convention work
        // (#612) made the snapshot blog-independent - the uploads root is
        // always the main site's uploads dir, so a snapshot saved from
        // any blog compares equal in any other blog's context, and the
        // recovery (one shared config, one set of rules) is idempotent
        // no matter which blog's cron or request triggers it.

        if (!Config::hasStoredConfig()) {
            return;
        }
        $oldConfig = Config::loadConfig();
        if ($oldConfig === false) {
            // corrupt or unreadable - not something to recover from here
            return;
        }

        $result = self::detect($oldConfig);
        if (!$result['checked'] || !$result['drift']) {
            return;
        }

        $config = Config::fix($oldConfig, false);
        if ($config === false) {
            return;
        }

        // When the document root stopped cooperating, the doc-root structure
        // can no longer be used. Persist the effective structure, so that the
        // generated rules, the wod options and the options UI all reflect
        // reality (the structure cannot be configured to doc-root when it
        // will not work).
        $structureFlipped = false;
        if (self::shouldFlipToImageRoots($config, Paths::canUseDocRootForStructuringCacheDir())) {
            $config['destination-structure'] = 'image-roots';
            $structureFlipped = true;
        }

        // Recover by regenerating. Note that a failed regeneration leaves the
        // old config and rules untouched (they are simply not overwritten),
        // which is recorded and reported rather than retried blindly.        
        $recovery = Config::saveConfigurationAndHTAccess($config, true);
        $recovered = (
            is_array($recovery) &&
            isset($recovery['saved-both-config']) &&
            $recovery['saved-both-config']
        );

        $numMoved = 0;
        $numFailedMoving = 0;
        if ($recovered && $structureFlipped) {
            // The converted files live in the doc-root layout
            // (cache/doc-root/<rel>) - move them to the new image-roots layout
            // (cache/<root-id>). CacheMover locates the old folders through the
            // save-time definitions in the old config, because the current
            // document root cannot be used for that anymore (#659).
            list($numMoved, $numFailedMoving) = CacheMover::move($config, $oldConfig);
        }

        self::storePlatformChangeEvent([
            'time' => time(),
            'changes' => $result['changes'],
            'recovered' => $recovered,
            'structure-flipped' => $structureFlipped,
            'moved' => $numMoved,
            'failed-moving' => $numFailedMoving,
        ]);

        // Show a dismissable admin notice about it (all admin pages, #659).
        // Re-adding the same id after a previous dismissal re-queues it, and
        // the message file reads the event option at display time, so the
        // notice always reflects the latest event.
        DismissableGlobalMessages::addDismissableMessage('general/platform-change-detected');
    }

    /**
     * Hooked to "init" (runs on every WordPress request, front-end included
     * - recovery must not rely on admin logins, #659).
     *
     * - Lazily schedules the daily platform-change check, so that existing
     *   installations get it without a migration bump.
     * - The flag lives in the WebP Express content dir (wp-content/webp-express)
     *   - never inside the plugin dir, where security plugins would flag an
     *   unexpected file in their integrity checks. The scripts that failed
     *   before locating the content dir through the configuration plant it
     *   there by inspection (PathHelper::guessWebPExpressContentDir) - or not
     *   at all, when even that cannot safely establish the folder (moved
     *   plugin dir). Whichever way it was planted, it is in this folder, so
     *   one check here covers it (file_exists resolves symlinks, so the
     *   possibly-resolved spelling the scripts used does not matter).
     *   No flag planted: the daily overdue-fallback covers the recovery.
     * - Fallback for the daily check: when the recurring event is more than
     *   an hour overdue (which means the spawn is not working on this host),
     *   run the check here too and reschedule, so the daily cadence is kept
     *   without depending on the spawn.
     * - The check itself decides whether anything is actually wrong, so a
     *   flag planted by a crafted request is harmless (it only costs one
     *   cheap comparison).
     */
    public static function maybeScheduleCheck() {
        if (!function_exists('wp_next_scheduled')) {
            return;
        }
        $next = wp_next_scheduled('webp_express_task_platform_change_check');
        if ($next === false) {
            wp_schedule_event(time(), 'daily', 'webp_express_task_platform_change_check');
            $next = time();
        }

        $flagFile = Paths::getWebPExpressContentDirAbs() . '/platform-change.flag';
        if (@file_exists($flagFile)) {
            @unlink($flagFile);
            self::runCheckAndRecover();
            return;
        }

        // WP-Cron fallback: on hosts where the spawn does not work, the daily
        // event stays overdue forever. Run the check here (cheap when nothing
        // has changed) and reschedule, so the daily cadence is kept (#659).
        // The grace period is generous: on hosts where the spawn works, the
        // event fires within moments of becoming due, so this never kicks in.
        if (is_numeric($next) && ($next < time() - 3600)) {
            self::runCheckAndRecover();
            wp_clear_scheduled_hook('webp_express_task_platform_change_check');
            wp_schedule_event(time(), 'daily', 'webp_express_task_platform_change_check');
        }
    }
}

