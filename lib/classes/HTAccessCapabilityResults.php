<?php

namespace WebPExpress;

/**
 * Storage for the .htaccess capability test results (#690).
 *
 * The results are HTTP loopback probes (`Config::runCapabilityTests()`),
 * expensive to refresh and refreshed only when the generated files are
 * rewritten. They therefore live in their own site option, separate from
 * both the main configuration and the (cheap, stamped on every save)
 * environment snapshot. This class is the single access point: consumers
 * read the stored results here, or run the tests explicitly.
 */
class HTAccessCapabilityResults
{
    /**
     * Site option holding the .htaccess capability test results (#690).
     */
    const OPTION = 'webp-express-htaccess-results';

    /**
     * The stored .htaccess capability test results (#690).
     *
     * Primary store: the dedicated "webp-express-htaccess-results" site
     * option. For backwards compatibility a legacy top-level
     * "base-htaccess-on-these-capability-tests" value carried by the given
     * config is honoured too (configs the migration has not reached yet,
     * and fabricated configs in tests). The brief #684 placement inside
     * the environment snapshot never shipped, so it needs no fallback.
     *
     * @param  array|null  $config   Loaded config (optional, legacy fallback)
     *
     * @return  array|false   The stored results, or false when none exist
     */
    public static function getStoredResults($config = null)
    {
        if (function_exists('get_site_option')) {
            $results = get_site_option(self::OPTION, false);
            if (is_array($results)) {
                return $results;
            }
        }
        if (is_array($config) && isset($config['base-htaccess-on-these-capability-tests']) &&
            is_array($config['base-htaccess-on-these-capability-tests'])) {
            return $config['base-htaccess-on-these-capability-tests'];
        }
        return false;
    }

    /**
     * Persist .htaccess capability test results to their dedicated site
     * option (#690). The stored set is the build input of the on-disk
 * .htaccess files: it must record the results those files were tailored
 * with, so callers persist a merged set whenever generation used values
 * beyond the previously stored ones. An unchanged value counts as success:
     * update_site_option() returns false in that case, which is not a
     * failure.
     *
     * @param  array  $results
     *
     * @return boolean
     */
    public static function saveResults($results) {
        if (!function_exists('get_site_option') || !function_exists('update_site_option')) {
            return false;
        }
        $existing = get_site_option(self::OPTION, false);
        if (is_array($existing) && ($existing == $results)) {
            return true;
        }
        return (update_site_option(self::OPTION, $results) !== false);
    }
}
