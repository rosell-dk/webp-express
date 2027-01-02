<?php

namespace WebPExpress;

/**
 * WordPress-side consumer for the marker flags planted by the standalone
 * scripts (WebPOnDemand / WebPRealizer) - see Flags and #687.
 *
 * The flags are empty marker files in direction-specific folders under
 * "flags" in the content dir ("to-wordpress" / "to-standalone"). The
 * standalone side only records *that* something happened; all diagnosis
 * happens here against the current configuration.
 *
 * - ewww-failed: ewww was in the stack and failed a conversion. The reason
 *   is unknown (could be API key, quota, a corrupt source image, ...).
 *   After repeated failures the ewww converter is temporarily paused
 *   (paused-until) - it is never deactivated or have its keys rotated here.
 * - conversion-failure: a conversion/serving attempt failed. After a small
 *   threshold the active converters are probed with the known-good test
 *   image. Converters are never deactivated automatically; the probe is
 *   only used to decide whether any converter is operable at all. When no
 *   working and active converter remains, both redirections to the
 *   standalone scripts are turned off, alter-html's "only-for-webps-that-
 *   exists" is forced on and the .htaccess rules are regenerated, with an
 *   admin notice explaining what happened.
 *
 * Counters live on the WordPress side (a site option): each flag only says
 * "at least one occurrence since last check". Failures older than
 * FAILURE_WINDOW_SECONDS are forgotten.
 */
class ConversionErrorRecovery
{
    const EVENT_OPTION = 'webp-express-conversion-problem-event';
    const MESSAGE_ID = 'general/conversion-problems';
    const COUNTERS_OPTION = 'webp-express-flag-counters';

    /**
     * How long the ewww converter is paused after repeated failures (#687).
     */
    const EWWW_PAUSE_SECONDS = 3600;

    /**
     * Number of WordPress-side flag observations before pausing ewww.
     */
    const EWWW_FAILURE_THRESHOLD = 3;

    /**
     * Number of generic conversion failures before probing the converters.
     */
    const CONVERTER_FAILED_THRESHOLD = 3;

    /**
     * Failure observations older than this are forgotten. Counters use a
     * fixed window anchored at the first failure: when the window expires,
     * the next failure starts a fresh count. This is intentional so a slow
     * trickle does not keep a stale counter alive forever.
     */
    const FAILURE_WINDOW_SECONDS = 86400;

    /**
     * Minimum time between converter test probes, regardless of counters,
     * so repeated failures cannot make front-end requests run expensive
     * conversion probes more than once per hour.
     */
    const PROBE_COOLDOWN_SECONDS = 3600;

    const LAST_PROBE_KEY = '__last-probe';

    public static function storeEvent($event)
    {
        if (!function_exists('update_site_option')) {
            return false;
        }
        return update_site_option(self::EVENT_OPTION, $event);
    }

    public static function getEvent()
    {
        if (!function_exists('get_site_option')) {
            return false;
        }
        return get_site_option(self::EVENT_OPTION, false);
    }

    private static function makeEmptyResult()
    {
        return [
            'paused-converters' => [],
            'failed-converters' => [],
            'ewww-failed' => false,
            'any-converter-passed' => false,
            'delivery-disabled' => false,
            'alter-html-option-changed' => false,
        ];
    }

    private static function mergeResult(&$target, $source)
    {
        if (!is_array($source)) {
            return;
        }
        foreach ($source as $key => $value) {
            if ($key === 'failed-converters' || $key === 'paused-converters') {
                if (is_array($value)) {
                    foreach ($value as $converterId) {
                        if (!in_array($converterId, $target[$key], true)) {
                            $target[$key][] = $converterId;
                        }
                    }
                }
            } elseif (isset($target[$key]) && is_bool($target[$key])) {
                $target[$key] = ($target[$key] || (bool) $value);
            }
        }
    }

    /**
     * Pause the ewww converter(s) temporarily after consistent failures.
     *
     * Pure - no IO, no WordPress. Never deactivates, never touches keys.
     * The converter comes back automatically when paused-until expires.
     *
     * @param  array         $config
     * @param  integer|null  $now    Injectable for tests
     *
     * @return array  ['config' => array, 'result' => array]
     */
    public static function pauseEwwwInConfig($config, $now = null)
    {
        $result = self::makeEmptyResult();
        if (!is_array($config) || !isset($config['converters']) || !is_array($config['converters'])) {
            return ['config' => $config, 'result' => $result];
        }
        if (is_null($now)) {
            $now = time();
        }

        foreach ($config['converters'] as &$c) {
            if (!isset($c['converter']) || ($c['converter'] != 'ewww')) {
                continue;
            }
            if (isset($c['deactivated']) && $c['deactivated']) {
                continue;
            }
            if (isset($c['paused-until']) && is_numeric($c['paused-until']) && ((int) $c['paused-until'] > $now)) {
                // Already paused; nothing to do.
                continue;
            }
            $c['paused-until'] = $now + self::EWWW_PAUSE_SECONDS;
            $result['ewww-failed'] = true;
            if (!in_array('ewww', $result['paused-converters'], true)) {
                $result['paused-converters'][] = 'ewww';
            }
        }
        unset($c);

        return ['config' => $config, 'result' => $result];
    }

    /**
     * Evaluate a converter test-probe against the active (non-deactivated,
     * non-paused) converters. This does NOT deactivate failing converters -
     * they remain configured as fallbacks (#687). It only reports which
     * active converters failed and whether any active converter passed.
     * Pure - no IO, no WordPress.
     *
     * @param  array  $config
     * @param  array  $failedConverterErrors  Map of converter id => error message
     *
     * @return  array  ['config' => array, 'result' => array]
     */
    public static function evaluateConverterProbe($config, $failedConverterErrors)
    {
        $result = self::makeEmptyResult();
        if (!is_array($config) || !isset($config['converters']) || !is_array($config['converters']) ||
            !is_array($failedConverterErrors)) {
            // Fail closed: an invalid config has not proven any converter
            // operational.
            $result['any-converter-passed'] = false;
            return ['config' => $config, 'result' => $result];
        }

        $anyPassed = false;
        foreach (ConvertersHelper::getActiveConverters($config) as $c) {
            if (!isset($c['converter'])) {
                continue;
            }
            $converterId = $c['converter'];
            if (array_key_exists($converterId, $failedConverterErrors)) {
                if (!in_array($converterId, $result['failed-converters'], true)) {
                    $result['failed-converters'][] = $converterId;
                }
            } else {
                $anyPassed = true;
            }
        }
        $result['any-converter-passed'] = $anyPassed;
        return ['config' => $config, 'result' => $result];
    }

    /**
     * Whether any working and active converter remains.
     *
     * @return  boolean
     */
    public static function isAnyConverterOperational($config)
    {
        return (count(ConvertersHelper::getWorkingAndActiveConverters($config)) > 0);
    }

    /**
     * Turn off both redirections to the standalone scripts, leaving the
     * direct delivery of already converted webps alone, and make sure Alter
     * HTML stops referencing webps that do not exist yet. Pure.
     *
     * @return  array  The modified config (unchanged when already set)
     */
    public static function disableDeliveryInConfig($config)
    {
        if (!is_array($config)) {
            return $config;
        }
        if (!empty($config['enable-redirection-to-converter']) ||
            !empty($config['enable-redirection-to-webp-realizer'])) {
            $config['enable-redirection-to-converter'] = false;
            $config['enable-redirection-to-webp-realizer'] = false;
        }
        if (!isset($config['alter-html']) || !is_array($config['alter-html'])) {
            $config['alter-html'] = [];
        }
        if (empty($config['alter-html']['only-for-webps-that-exists'])) {
            $config['alter-html']['only-for-webps-that-exists'] = true;
        }
        return $config;
    }

    private static function redirectionChanged($oldConfig, $newConfig)
    {
        foreach (['enable-redirection-to-converter', 'enable-redirection-to-webp-realizer'] as $key) {
            $old = !empty($oldConfig[$key]);
            $new = !empty($newConfig[$key]);
            if ($old !== $new) {
                return true;
            }
        }
        return false;
    }

    /**
     * Run a probe conversion for the current converters.
     *
     * @return  array|null  Map of converter id => error message, or null
     *                      when the probe could not run (retry later)
     */
    private static function probeConverterStatuses($config, $services)
    {
        $testResult = null;
        if (isset($services['converter-status']) && is_callable($services['converter-status'])) {
            $testResult = call_user_func($services['converter-status']);
        } else {
            $testResult = TestRun::getConverterStatus();
        }
        if (!is_array($testResult)) {
            return null;
        }
        if (isset($testResult['errors']) && is_array($testResult['errors'])) {
            return $testResult['errors'];
        }
        // Allow the injected probe to return the errors map directly.
        return $testResult;
    }

    private static function getCounters()
    {
        if (!function_exists('get_site_option')) {
            return [];
        }
        $counters = get_site_option(self::COUNTERS_OPTION, []);
        return is_array($counters) ? $counters : [];
    }

    private static function saveCounters($counters)
    {
        if (!function_exists('update_site_option')) {
            return false;
        }
        $existing = self::getCounters();
        if ($existing == $counters) {
            return true;
        }
        return (update_site_option(self::COUNTERS_OPTION, $counters) !== false);
    }

    private static function stripPausedUntil($config)
    {
        if (!is_array($config) || !isset($config['converters']) || !is_array($config['converters'])) {
            return $config;
        }
        foreach ($config['converters'] as &$converter) {
            if (is_array($converter) && isset($converter['paused-until'])) {
                unset($converter['paused-until']);
            }
        }
        unset($converter);
        return $config;
    }

    /**
     * Increment a failure counter using a fixed window anchored at the
     * first observed failure. Once the window has elapsed the counter
     * starts over from 1 (see FAILURE_WINDOW_SECONDS).
     */
    private static function incrementCounter(&$counters, $flagName, $now)
    {
        $state = (isset($counters[$flagName]) && is_array($counters[$flagName]))
            ? $counters[$flagName]
            : [];
        $count = (isset($state['count']) && is_numeric($state['count'])) ? (int) $state['count'] : 0;
        $since = (isset($state['since']) && is_numeric($state['since'])) ? (int) $state['since'] : $now;
        if (($now - $since) > self::FAILURE_WINDOW_SECONDS) {
            $count = 0;
            $since = $now;
        }
        $count++;
        $counters[$flagName] = [
            'count' => $count,
            'since' => $since,
        ];
        return $count;
    }

    /**
     * Consume the conversion-related flags and self-heal the configuration.
     *
     * Called from Flags::processIfAny() (the single flag hook).
     *
     * @param  string|null  $contentDir  The WebP Express content dir.
     *                                   Defaults to Paths::getWebPExpressContentDirAbs().
     * @param  array        $services    Injectable probes for tests:
     *                                   - "converter-status": callable() => errors map
     *                                   - "now": integer current timestamp
     *
     * @return  boolean  True when a flag led to a configuration change or an
     *                   action worth reporting.
     */
    public static function processFlagsIfExists($contentDir = null, $services = [])
    {
        if (is_null($contentDir)) {
            $contentDir = Paths::getWebPExpressContentDirAbs();
        }

        // Check for a stored config before consuming the flags, so a
        // subsite/request without config does not discard observations
        // that another site with config can still diagnose.
        if (!Config::hasStoredConfig()) {
            return false;
        }

        $hadEwwwFlag = Flags::take(Flags::EWWW_FAILED, $contentDir);
        $hadConversionFlag = Flags::take(Flags::CONVERSION_FAILURE, $contentDir);
        if (!$hadEwwwFlag && !$hadConversionFlag) {
            return false;
        }

        $config = Config::loadConfigAndFix(false);
        if (!is_array($config)) {
            return false;
        }

        $now = (isset($services['now']) && is_numeric($services['now']) && ((int) $services['now'] > 0))
            ? (int) $services['now']
            : time();

        $originalConfig = $config;
        $result = self::makeEmptyResult();
        $counters = self::getCounters();

        $flagsTaken = [];
        $actions = [];
        if ($hadEwwwFlag) {
            $flagsTaken[] = Flags::EWWW_FAILED;
            if (self::incrementCounter($counters, Flags::EWWW_FAILED, $now) >= self::EWWW_FAILURE_THRESHOLD) {
                $actions[] = Flags::EWWW_FAILED;
            }
        }
        if ($hadConversionFlag) {
            $flagsTaken[] = Flags::CONVERSION_FAILURE;
            if (self::incrementCounter($counters, Flags::CONVERSION_FAILURE, $now) >= self::CONVERTER_FAILED_THRESHOLD) {
                $actions[] = Flags::CONVERSION_FAILURE;
            }
        }

        if (in_array(Flags::EWWW_FAILED, $actions, true)) {
            $outcome = self::pauseEwwwInConfig($config, $now);
            $config = $outcome['config'];
            self::mergeResult($result, $outcome['result']);
        }

        $probeRan = false;
        $probeErrors = [];
        if (in_array(Flags::CONVERSION_FAILURE, $actions, true)) {
            $lastProbe = (isset($counters[self::LAST_PROBE_KEY]) && is_numeric($counters[self::LAST_PROBE_KEY]))
                ? (int) $counters[self::LAST_PROBE_KEY]
                : 0;
            if (($now - $lastProbe) >= self::PROBE_COOLDOWN_SECONDS) {
                // Record the probe attempt even when the probe cannot run,
                // so repeated failures cannot hammer the probe on every
                // front-end request.
                $counters[self::LAST_PROBE_KEY] = $now;
                $probeErrors = self::probeConverterStatuses($config, $services);
                if (!is_null($probeErrors)) {
                    $probeRan = true;
                    $outcome = self::evaluateConverterProbe($config, $probeErrors);
                    $config = $outcome['config'];
                    self::mergeResult($result, $outcome['result']);
                }
            }
        }

        // Delivery is only disabled after a real test probe showed that no
        // active converter is operational. Below the probe threshold (or
        // when the probe is cooling down) stale "working" flags and paused
        // converters must not trigger a permanent config change.
        if ($probeRan) {
            // Trust the known-good test probe over possibly stale "working"
            // flags in the config.
            $isOperational = false;
            foreach (ConvertersHelper::getActiveConverters($config) as $c) {
                if (!isset($c['converter'])) {
                    continue;
                }
                if (!array_key_exists($c['converter'], $probeErrors)) {
                    $isOperational = true;
                    break;
                }
            }

            if (!$isOperational) {
                $beforeDisable = $config;
                $disabled = self::disableDeliveryInConfig($config);
                if ($disabled !== $beforeDisable) {
                    $config = $disabled;
                    if (!empty($beforeDisable['enable-redirection-to-converter']) ||
                        !empty($beforeDisable['enable-redirection-to-webp-realizer'])) {
                        $result['delivery-disabled'] = true;
                    }
                    $alterHtmlWasEnabled = !empty($beforeDisable['alter-html']['enabled']);
                    $wasReferencingMissingWebps = empty($beforeDisable['alter-html']['only-for-webps-that-exists']);
                    $nowReferencingOnlyExisting = !empty($config['alter-html']['only-for-webps-that-exists']);
                    if ($alterHtmlWasEnabled && $wasReferencingMissingWebps && $nowReferencingOnlyExisting) {
                        $result['alter-html-option-changed'] = true;
                    }
                }
            }
        }

        $changed = ($config !== $originalConfig);
        $saved = true;
        if ($changed) {
            $onlyPausedChanged = (
                self::stripPausedUntil($config) == self::stripPausedUntil($originalConfig)
            );
            if ($onlyPausedChanged) {
                // Pause state is communicated to the standalone scripts by
                // the expiring reverse flag, so no wod-options rewrite is
                // needed for a pure pause change.
                $saved = Config::saveConfiguration($config);
            } elseif (self::redirectionChanged($originalConfig, $config)) {
                $saveResult = RuntimeConfigGenerator::saveConfigurationAndHTAccess($config);
                $saved = $saveResult->isFullSuccess();
            } else {
                $saved = RuntimeConfigGenerator::saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded($config);
            }
        }

        if (!$saved) {
            // Put the consumed flags back so the next request can retry.
            foreach ($flagsTaken as $flagName) {
                Flags::plant($flagName, $contentDir);
            }
            return false;
        }

        if ($changed || $hadEwwwFlag) {
            Flags::setEwwwPausedUntil(
                $contentDir,
                ConvertersHelper::getPausedUntil($config, 'ewww'),
                $now
            );
        }

        // Reset counters for actions that completed. A conversion-failure
        // action whose probe could not run keeps its counter so the next
        // flag observation retries the probe.
        foreach ($actions as $flagName) {
            if (($flagName === Flags::CONVERSION_FAILURE) && !$probeRan) {
                continue;
            }
            unset($counters[$flagName]);
        }
        if (!self::saveCounters($counters)) {
            // Counter persistence failed: replant only below-threshold flags
            // whose counts were not stored, so no failure observations are
            // lost. Completed actions are idempotent, so replaying their
            // counter cannot extend an active pause or reapply a change.
            foreach ($flagsTaken as $flagName) {
                if (!in_array($flagName, $actions, true)) {
                    Flags::plant($flagName, $contentDir);
                }
            }
        }

        $hasActions = (
            count($result['paused-converters']) > 0 ||
            $result['ewww-failed'] ||
            $result['delivery-disabled'] ||
            $result['alter-html-option-changed']
        );
        if ($hasActions) {
            $event = array_merge([
                'time' => $now,
                'flags' => $flagsTaken,
            ], $result);
            self::storeEvent($event);
            if (class_exists('\WebPExpress\DismissableGlobalMessages')) {
                DismissableGlobalMessages::addDismissableMessage(self::MESSAGE_ID);
            }
        }

        return ($changed || $hasActions);
    }
}
