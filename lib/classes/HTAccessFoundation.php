<?php

namespace WebPExpress;

/**
 * Storage for the .htaccess foundation (#690): the build inputs the
 * on-disk .htaccess files were generated from.
 *
 * Plainly said, the capability tests exist to tailor the .htaccess files,
 * so the foundation records what those files were built with:
 *
 * - "capability-tests": the HTTP loopback probe results the rules were
 *   tailored with (`Config::runCapabilityTests()`),
 * - "wod-url-path": the URL path embedded in the rules for the on-demand
 *   scripts,
 * - "image-roots": the image-root definitions embedded in the rules.
 *
 * The foundation is stamped only when rules are (re)generated - never on
 * saves that leave the rules untouched - so it always describes the files
 * on disk. It is separate from the environment baseline
 * (`webp-express-environment-at-generation`, see `EnvironmentCheck`),
 * which is cheap, stamped on every save, and exists for drift detection.
 */
class HTAccessFoundation
{
    /**
     * Site option holding the .htaccess foundation (#690).
     */
    const OPTION = 'webp-express-htaccess-foundation';

    const CAPABILITY_TESTS_KEY = 'capability-tests';
    const WOD_URL_PATH_KEY = 'wod-url-path';
    const IMAGE_ROOTS_KEY = 'image-roots';

    /**
     * The stored .htaccess foundation, or false when none exists yet.
     *
     * @return  array|false
     */
    public static function getFoundation()
    {
        if (!function_exists('get_site_option')) {
            return false;
        }
        $foundation = get_site_option(self::OPTION, false);
        return is_array($foundation) ? $foundation : false;
    }

    /**
     * Persist the .htaccess foundation. An unchanged value counts as
     * success: update_site_option() returns false in that case, which is
     * not a failure.
     *
     * @param  array  $foundation
     *
     * @return boolean
     */
    public static function saveFoundation($foundation) {
        if (!function_exists('get_site_option') || !function_exists('update_site_option')) {
            return false;
        }
        $existing = get_site_option(self::OPTION, false);
        if (is_array($existing) && ($existing == $foundation)) {
            return true;
        }
        return (update_site_option(self::OPTION, $foundation) !== false);
    }

    /**
     * Merge capability test results into the foundation, preserving the
     * other build inputs.
     *
     * @param  array  $results
     *
     * @return boolean
     */
    public static function saveCapabilityTests($results) {
        $foundation = self::getFoundation();
        if ($foundation === false) {
            $foundation = [];
        }
        $foundation[self::CAPABILITY_TESTS_KEY] = $results;
        return self::saveFoundation($foundation);
    }

    /**
     * Record the full set of build inputs used for a rule generation:
     * the (possibly freshly merged) capability results plus the wod URL
     * path and image roots the rules embed. Called from rule generation
     * so the foundation always reflects what the files were built with.
     *
     * @param  array  $capabilityTests
     *
     * @return boolean
     */
    public static function saveBuildInputs($capabilityTests) {
        $foundation = self::getFoundation();
        if ($foundation === false) {
            $foundation = [];
        }
        $foundation[self::CAPABILITY_TESTS_KEY] = $capabilityTests;
        $foundation[self::WOD_URL_PATH_KEY] = Paths::getWodUrlPath();
        $foundation[self::IMAGE_ROOTS_KEY] = Paths::getImageRootsDef();
        return self::saveFoundation($foundation);
    }

    /**
     * The capability test results the current .htaccess files were built
     * with (#690).
     *
     * Primary store: the foundation's "capability-tests" entry. For
     * backwards compatibility a legacy top-level
     * "base-htaccess-on-these-capability-tests" value carried by the given
     * config is honoured too (configs the migration has not reached yet,
     * and fabricated configs in tests). The brief #684 placement inside
     * the environment snapshot never shipped, so it needs no fallback.
     *
     * @param  array|null  $config   Loaded config (optional, legacy fallback)
     *
     * @return  array|false   The stored results, or false when none exist
     */
    public static function getCapabilityTests($config = null)
    {
        $foundation = self::getFoundation();
        if ($foundation !== false && isset($foundation[self::CAPABILITY_TESTS_KEY]) &&
            is_array($foundation[self::CAPABILITY_TESTS_KEY])) {
            return $foundation[self::CAPABILITY_TESTS_KEY];
        }
        if (is_array($config) && isset($config['base-htaccess-on-these-capability-tests']) &&
            is_array($config['base-htaccess-on-these-capability-tests'])) {
            return $config['base-htaccess-on-these-capability-tests'];
        }
        return false;
    }
}
