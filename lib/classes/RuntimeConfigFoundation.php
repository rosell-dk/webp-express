<?php

namespace WebPExpress;

/**
 * Storage for the runtime-config foundation (#694, decision in #690).
 *
 * One site option holding what the runtime config files on disk (the .htaccess
 * rules and wod-options.json) were built from:
 *
 * - "capability-tests": the HTTP loopback probe results the rules were
 *   tailored with (`Config::runCapabilityTests()`),
 * - "wod-url-path": the URL path embedded in the rules for the on-demand
 *   scripts,
 * - "image-roots": the image-root definitions embedded in the rules. New
 *   definitions carry abs-path (always) and rel-path (when computable)
 *   (#696); legacy either/or definitions are preserved and understood
 *   verbatim,
 * - the doc-root availability flags and "document-root" used for drift
 *   detection (#659).
 *
 * The whole foundation is stamped only after a successful full generation
 * that writes both runtime config files. Saves that do not regenerate them
 * (pause-only, wod-only) leave it untouched, so the stored values keep
 * describing the files on disk and drift is never masked. Check frequency
 * remains independent: cheap keys can be compared often, while the
 * expensive capability probes only run on regeneration or a periodic check.
 */
class RuntimeConfigFoundation
{
    /**
     * Site option holding the foundation (#694).
     */
    const OPTION = 'webp-express-runtime-config-foundation';

    const CAPABILITY_TESTS_KEY = 'capability-tests';
    const WOD_URL_PATH_KEY = 'wod-url-path';
    const IMAGE_ROOTS_KEY = 'image-roots';

    /**
     * The stored foundation, or false when none exists yet.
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
     * Persist the foundation. An unchanged value counts as success:
     * update_site_option() returns false in that case, which is not a
     * failure.
     *
     * @param  array  $foundation
     *
     * @return boolean
     */
    public static function saveFoundation($foundation)
    {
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
     * Convert the legacy placements in a config into foundation keys,
     * preserving values verbatim. Handles both the raw legacy shape and the
     * flattened shape produced by ConfigToDatabaseMigrator.
     *
     * Legacy placements:
     * - "environment-when-config-was-saved" group (doc-root flags,
     *   document-root, image-roots, nested "paths-used-in-htaccess"),
     * - top-level "document-root",
     * - top-level "paths-used-in-htaccess",
     * - top-level "base-htaccess-on-these-capability-tests".
     *
     * @param  array|mixed  $config
     *
     * @return array  Foundation keys found in the config (possibly empty)
     */
    public static function fromLegacyConfig($config)
    {
        $foundation = [];
        if (!is_array($config)) {
            return $foundation;
        }

        $envKeys = [
            'doc-root-available',
            'doc-root-resolvable',
            'doc-root-usable-for-structuring',
            'document-root',
        ];

        if (isset($config['environment-when-config-was-saved']) &&
            is_array($config['environment-when-config-was-saved'])) {
            $group = $config['environment-when-config-was-saved'];
            foreach ($envKeys as $key) {
                if (array_key_exists($key, $group)) {
                    $foundation[$key] = $group[$key];
                }
            }
            if (isset($group[self::IMAGE_ROOTS_KEY]) && is_array($group[self::IMAGE_ROOTS_KEY])) {
                $foundation[self::IMAGE_ROOTS_KEY] = $group[self::IMAGE_ROOTS_KEY];
            }
            if (isset($group[self::WOD_URL_PATH_KEY])) {
                $foundation[self::WOD_URL_PATH_KEY] = $group[self::WOD_URL_PATH_KEY];
            }
            if (isset($group['paths-used-in-htaccess']) && is_array($group['paths-used-in-htaccess'])) {
                $paths = $group['paths-used-in-htaccess'];
                if (!array_key_exists(self::WOD_URL_PATH_KEY, $foundation) &&
                    isset($paths[self::WOD_URL_PATH_KEY])) {
                    $foundation[self::WOD_URL_PATH_KEY] = $paths[self::WOD_URL_PATH_KEY];
                }
                if (!array_key_exists(self::IMAGE_ROOTS_KEY, $foundation) &&
                    isset($paths[self::IMAGE_ROOTS_KEY]) &&
                    is_array($paths[self::IMAGE_ROOTS_KEY])) {
                    $foundation[self::IMAGE_ROOTS_KEY] = $paths[self::IMAGE_ROOTS_KEY];
                }
            }
        }

        if (!isset($foundation['document-root']) && isset($config['document-root'])) {
            $foundation['document-root'] = $config['document-root'];
        }

        if (isset($config['paths-used-in-htaccess']) &&
            is_array($config['paths-used-in-htaccess'])) {
            $paths = $config['paths-used-in-htaccess'];
            if (!array_key_exists(self::WOD_URL_PATH_KEY, $foundation) &&
                isset($paths[self::WOD_URL_PATH_KEY])) {
                $foundation[self::WOD_URL_PATH_KEY] = $paths[self::WOD_URL_PATH_KEY];
            }
            if (!array_key_exists(self::IMAGE_ROOTS_KEY, $foundation) &&
                isset($paths[self::IMAGE_ROOTS_KEY]) &&
                is_array($paths[self::IMAGE_ROOTS_KEY])) {
                $foundation[self::IMAGE_ROOTS_KEY] = $paths[self::IMAGE_ROOTS_KEY];
            }
        }

        if (!array_key_exists(self::WOD_URL_PATH_KEY, $foundation) &&
            isset($config[self::WOD_URL_PATH_KEY])) {
            $foundation[self::WOD_URL_PATH_KEY] = $config[self::WOD_URL_PATH_KEY];
        }

        if (isset($config['base-htaccess-on-these-capability-tests']) &&
            is_array($config['base-htaccess-on-these-capability-tests'])) {
            $foundation[self::CAPABILITY_TESTS_KEY] =
                $config['base-htaccess-on-these-capability-tests'];
        }

        return $foundation;
    }

    /**
     * The stored foundation, read tolerantly: the site option first, with
     * legacy config placements filling in missing keys (not-yet-migrated
     * configs and fabricated configs in tests). Option values always win.
     *
     * @param  array|null  $config
     *
     * @return array|false  False if there is no foundation at all
     */
    public static function getStoredFoundation($config = null)
    {
        $stored = self::getFoundation();
        $merged = ($stored === false) ? [] : $stored;
        $legacy = self::fromLegacyConfig($config);
        foreach ($legacy as $key => $value) {
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = $value;
            }
        }
        if ($stored === false && count($legacy) === 0) {
            return false;
        }
        return $merged;
    }

    /**
     * Stamp the foundation from the current environment plus the exact
     * capability results used for the generation. Call only after a
     * successful full generation of both runtime config files.
     *
     * @param  array  $capabilityTests
     *
     * @return boolean
     */
    public static function stamp($capabilityTests)
    {
        $foundation = EnvironmentSnapshot::getEnvironmentSnapshot();
        $foundation[self::CAPABILITY_TESTS_KEY] = $capabilityTests;
        return self::saveFoundation($foundation);
    }

    /**
     * Are all capability test keys present? Values may be null (could not be
     * determined); the keys produced by Config::runCapabilityTests() are what
     * makes a stored set complete enough for consumers to branch on without
     * undefined-key fallbacks.
     *
     * @param  array|mixed  $capabilityTests
     *
     * @return boolean
     */
    public static function isCompleteCapabilityTests($capabilityTests)
    {
        if (!is_array($capabilityTests)) {
            return false;
        }
        $keys = [
            'passThroughHeaderWorking',
            'passThroughEnvWorking',
            'modRewriteWorking',
            'modHeaderWorking',
            'canRunTestScriptInWOD',
            'canRunTestScriptInWOD2',
        ];
        foreach ($keys as $key) {
            if (!array_key_exists($key, $capabilityTests)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The capability test results the current runtime config files were built
     * with (#694).
     *
     * Primary store is the foundation's "capability-tests" entry. For
     * backwards compatibility a legacy top-level
     * "base-htaccess-on-these-capability-tests" value carried by the given
     * config is honoured too (configs the migration has not reached yet,
     * and fabricated configs in tests).
     *
     * @param  array|null  $config   Loaded config (optional, legacy fallback)
     *
     * @return  array|false   The stored results, or false when none exist
     */
    public static function getCapabilityTests($config = null)
    {
        $foundation = self::getStoredFoundation($config);
        if ($foundation !== false &&
            isset($foundation[self::CAPABILITY_TESTS_KEY]) &&
            is_array($foundation[self::CAPABILITY_TESTS_KEY])) {
            return $foundation[self::CAPABILITY_TESTS_KEY];
        }
        return false;
    }

    /**
     * The paths the .htaccess rules embedded when the runtime config files were
     * last written: the "wod-url-path" the rules point to and the
     * image-roots definitions they were built from.
     *
     * Reads the foundation, with legacy config placements as fallback.
     *
     * @param  array|null  $config
     *
     * @return array|false
     */
    public static function getStoredPathsUsedInHtaccess($config = null)
    {
        $foundation = self::getStoredFoundation($config);
        if ($foundation !== false && isset($foundation[self::WOD_URL_PATH_KEY])) {
            $stored = [
                'wod-url-path' => $foundation[self::WOD_URL_PATH_KEY],
            ];
            if (isset($foundation[self::IMAGE_ROOTS_KEY]) &&
                is_array($foundation[self::IMAGE_ROOTS_KEY])) {
                $stored['image-roots'] = $foundation[self::IMAGE_ROOTS_KEY];
            }
            return $stored;
        }
        return false;
    }
}
