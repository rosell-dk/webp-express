<?php

namespace WebPExpress;

class ScriptsBlockedHealthCheck
{
    const MESSAGE_ID = 'general/scripts-blocked';
    const STATE_KEY_LAST_CHECK = 'last-scripts-blocked-check';
    const STATE_KEY_BLOCKED = 'scripts-blocked-detected';
    const CHECK_INTERVAL_SECONDS = 604800; // 7 days



    public static function isBlockedByKadenceSecurity()
    {
        $storage = get_option('itsec-storage', null);
        if (!is_array($storage) && function_exists('get_site_option')) {
            $storage = get_site_option('itsec-storage', null);
        }
        if (is_array($storage) && isset($storage['system-tweaks'])) {
            $systemTweaks = $storage['system-tweaks'];
            $pluginsPhp = null;
            if (is_array($systemTweaks) && array_key_exists('plugins_php', $systemTweaks)) {
                $pluginsPhp = $systemTweaks['plugins_php'];
            } elseif (is_object($systemTweaks) && isset($systemTweaks->plugins_php)) {
                $pluginsPhp = $systemTweaks->plugins_php;
            }
            if ($pluginsPhp !== null) {
                return !empty($pluginsPhp);
            }
        }

        // Fallback: use ITSEC API when available (covers fresh installs where the
        // setting is at its default but not yet persisted in itsec-storage).
        if (class_exists('ITSEC_Modules') && method_exists('ITSEC_Modules', 'get_setting')) {
            $pluginsPhp = \ITSEC_Modules::get_setting('system-tweaks', 'plugins_php', null);
            if ($pluginsPhp !== null) {
                return !empty($pluginsPhp);
            }
        }

        return false;
    }

    public static function check()
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return;
        }

        $config = Config::loadConfig();
        if (!is_array($config)) {
            // No config saved yet; fall back to defaults (redirection is enabled by default).
            $config = Config::getDefaultConfig(true);
        }
        $redirectionEnabled = (!empty($config['enable-redirection-to-converter']) || !empty($config['enable-redirection-to-webp-realizer']));
        if (!$redirectionEnabled) {
            DismissableGlobalMessages::dismissMessage(self::MESSAGE_ID);
            State::setState(self::STATE_KEY_BLOCKED, false);
            return;
        }

        $wasBlocked = State::getState(self::STATE_KEY_BLOCKED, false);        

        // Kadence/Solid/iThemes Security "Disable PHP in Plugins" is a definitive conflict:
        // it blocks direct requests to PHP files in the plugins folder, so redirection-to-converter
        // will not work. Detect it directly (cheap option read) on every admin load so the notice
        // appears immediately when the setting is enabled (its default is on).
        $blockedByKadence = self::isBlockedByKadenceSecurity();
        if ($blockedByKadence) {
            if (!$wasBlocked) {
                DismissableGlobalMessages::addDismissableMessage(self::MESSAGE_ID);
                State::setState(self::STATE_KEY_BLOCKED, true);
            }
            return;
        }

        // Not blocked by Kadence. Use the throttled ping probe for other causes.
        // Also re-check when we were previously blocked, so a fix is detected promptly.
        $lastCheck = State::getState(self::STATE_KEY_LAST_CHECK, 0);
        $throttleElapsed = ((time() - intval($lastCheck)) >= self::CHECK_INTERVAL_SECONDS);
        if (!$wasBlocked && !$throttleElapsed) {
            return;
        }

        $canRunInWod = HTAccessCapabilityTestRunner::canRunTestScriptInWOD();
        $canRunInWod2 = HTAccessCapabilityTestRunner::canRunTestScriptInWOD2();

        // Only act on a definitive "blocked" result. null means the HTTP request failed,
        // which is not proof that direct PHP execution is disabled.
        $blocked = (($canRunInWod === false) && ($canRunInWod2 === false));

        if ($blocked) {
            // Only notify on transition (or first detection). This respects dismissal
            // while the problem persists, but will notify again if it recurs later.
            if (!$wasBlocked) {
                DismissableGlobalMessages::addDismissableMessage(self::MESSAGE_ID);
                State::setState(self::STATE_KEY_BLOCKED, true);
            }
        } else {
            // Fixed or inconclusive: clear so we can notify again if it recurs.
            DismissableGlobalMessages::dismissMessage(self::MESSAGE_ID);
            State::setState(self::STATE_KEY_BLOCKED, false);
        }

        State::setState(self::STATE_KEY_LAST_CHECK, time());
    }
}
