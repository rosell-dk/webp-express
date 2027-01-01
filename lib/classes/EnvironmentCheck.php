<?php

namespace WebPExpress;

use \WebPExpress\CacheMover;
use \WebPExpress\Config;
use \WebPExpress\DismissableGlobalMessages;
use \WebPExpress\Paths;

/**
 * Detects changes in the platform configuration since the generated files
 * were last written - "image-root drift" - and recovers by regenerating
 * (#659).
 *
 * The snapshot data and pure comparison live in EnvironmentSnapshot; this
 * class owns the drift check decision and recovery orchestration.
 */
class EnvironmentCheck
{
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
        $stored = EnvironmentSnapshot::getStoredSnapshot($config);
        if ($stored === false) {
            return ['checked' => false, 'drift' => false, 'changes' => []];
        }
        $result = EnvironmentSnapshot::compareSnapshots(
            $stored,
            EnvironmentSnapshot::getEnvironmentSnapshot()
        );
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
     * use. The save funnel stamps a fresh generated-files foundation, so the
     * next check will not fire again.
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
}
