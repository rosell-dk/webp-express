<?php

namespace WebPExpress;

/**
 * Reliable, deferred regeneration after a migration chain (#683).
 *
 * Migrations used to each schedule
 * 'webp_express_task_regenerate_config_and_htaccess' as a WP-Cron
 * event. That has two problems: WP-Cron may never run (disabled
 * cron, no traffic), and running the regeneration inside the
 * migration request is worse - it does HTTP loopback capability
 * tests, which can hang or error right after a plugin update
 * (maintenance mode, cold caches), making a regeneration failure
 * look like a failed plugin update.
 *
 * So migrations only *request* regeneration. The request is
 * persisted in a site option, a cron event is scheduled as a
 * backstop, and the actual regeneration runs on a later, ordinary
 * admin request - after the upgrade has fully finished - via
 * AdminInit::runPendingRegenerationIfDue(). Whichever path runs it
 * first clears the flag (see RuntimeConfigGenerator::regenerateConfigAndHtaccessFiles).
 * Failures are contained (preflight checks, try/catch, bounded
 * attempts); uncatchable fatals remain possible in any execution
 * model, but they no longer surface as update errors. If the
 * regeneration keeps failing, the flag stays set (marked failed),
 * auto-retries stop, and the user is informed with a persistent
 * notice until a regeneration (manual save, cron retry) succeeds.
 */
class MigrationRegenerator
{
    const PENDING_OPTION = 'webp-express-regeneration-pending';
    const MAX_ATTEMPTS = 3;
    const FAILED_MESSAGE_ID = 'general/regeneration-failed';

    private static $regenerationRequested = false;

    /**
     * Flag that the stored config and the runtime config files (wod-options,
     * .htaccess rules) need regeneration once the upgrade has settled.
     * Persists the request and schedules the cron backstop; performs
     * no regeneration work itself.
     */
    public static function requestRegeneration()
    {
        self::$regenerationRequested = true;
        if (function_exists('update_site_option')) {
            // A fresh request always supersedes any pending/failed one:
            // retry afresh on a later request, never in this one.
            update_site_option(self::PENDING_OPTION, [
                'requested-at' => time(),
                'attempts' => 0,
            ]);
        }
        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time() + 1, 'webp_express_task_regenerate_config_and_htaccess');
        }
    }

    public static function isRegenerationRequested()
    {
        return self::$regenerationRequested;
    }

    /**
     * The persisted pending-regeneration flag, or false.
     *
     * @return array|false
     */
    public static function getPendingRegeneration()
    {
        if (!function_exists('get_site_option')) {
            return false;
        }
        $pending = get_site_option(self::PENDING_OPTION, false);
        return is_array($pending) ? $pending : false;
    }

    public static function clearPendingRegeneration()
    {
        if (function_exists('delete_site_option')) {
            delete_site_option(self::PENDING_OPTION);
        } elseif (function_exists('update_site_option')) {
            update_site_option(self::PENDING_OPTION, false);
        }
        if (class_exists('\WebPExpress\DismissableGlobalMessages')) {
            DismissableGlobalMessages::dismissMessage(self::FAILED_MESSAGE_ID);
        }
    }

    /**
     * Execute a pending regeneration, when due. Called on admin_init
     * (after the migration runner) by AdminInit. "Due" means this
     * request did not itself request regeneration, the flag predates
     * this request's second - the request that ran the migration never
     * regenerates - and the site is not mid-install or mid-update
     * (WP_INSTALLING / .maintenance).
     *
     * @return boolean  Whether a regeneration was performed successfully
     */
    public static function runPendingRegenerationIfDue()
    {
        if (self::isRegenerationRequested()) {
            // The request that requested regeneration (the migration
            // request) must never also perform it.
            return false;
        }
        $pending = self::getPendingRegeneration();
        if ($pending === false) {
            return false;
        }
        if (!empty($pending['failed'])) {
            // Auto-retries exhausted (#683): stay quiet on ordinary
            // requests until the cron backstop, a manual save, or a
            // fresh migration request resolves it. The user is
            // informed via the regeneration-failed notice.
            return false;
        }
        $requestedAt = isset($pending['requested-at']) ? intval($pending['requested-at']) : 0;
        if ($requestedAt >= time()) {
            return false;
        }
        if (defined('WP_INSTALLING') && WP_INSTALLING) {
            return false;
        }
        if (defined('ABSPATH') && file_exists(ABSPATH . '.maintenance')) {
            return false;
        }
        return self::performRegeneration($pending);
    }

    /**
     * Cron entry point (webp_express_task_regenerate_config_and_htaccess).
     * Routes through the same containment as the admin-request path,
     * so a failing cron run counts attempts and informs the user
     * instead of failing silently (#683). Also honours events
     * scheduled by older versions, when no flag exists.
     *
     * @return boolean
     */
    public static function regenerateFromCron()
    {
        $pending = self::getPendingRegeneration();
        if ($pending === false) {
            $pending = ['requested-at' => 0, 'attempts' => 0];
        }
        return self::performRegeneration($pending);
    }

    /**
     * Perform the regeneration with containment: failures increment
     * the attempt counter instead of escaping. When attempts are
     * exhausted the flag stays set, marked failed: auto-retries on
     * ordinary requests stop, a daily cron retry remains scheduled,
     * and the user is informed with a persistent notice until a
     * regeneration succeeds (#683).
     *
     * @param  array  $pending  The persisted flag
     * @return boolean
     */
    private static function performRegeneration($pending)
    {
        $attempts = isset($pending['attempts']) ? intval($pending['attempts']) : 0;
        $failed = false;
        try {
            $result = RuntimeConfigGenerator::regenerateConfigAndHtaccessFiles();
            // null = nothing to regenerate (no stored config or unfixable config)
            $failed = ($result !== null && !$result->isFullSuccess());
        } catch (\Exception $e) {
            $failed = true;
        } catch (\Throwable $e) {
            // PHP 7+ errors (TypeError etc). On PHP 5.6 this catch
            // simply never matches - the syntax parses there too.
            $failed = true;
        }

        if (!$failed) {
            self::clearPendingRegeneration();
            return true;
        }

        $attempts++;
        if (function_exists('update_site_option')) {
            $pending['attempts'] = $attempts;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $pending['failed'] = true;
            }
            update_site_option(self::PENDING_OPTION, $pending);
        }
        if ($attempts >= self::MAX_ATTEMPTS) {
            if (function_exists('wp_schedule_single_event')) {
                // Daily backstop retry; the user notice stays until healed
                wp_schedule_single_event(time() + (defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400), 'webp_express_task_regenerate_config_and_htaccess');
            }
            if (class_exists('\WebPExpress\DismissableGlobalMessages')) {
                DismissableGlobalMessages::addDismissableMessage(self::FAILED_MESSAGE_ID);
            }
        }
        return false;
    }
}
