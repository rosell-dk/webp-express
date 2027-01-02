<?php

namespace WebPExpress;

/**
 * Generation orchestration for the runtime config files (#700, #694, #698).
 *
 * Coordinates saving the main configuration (Config), writing or removing
 * wod-options.json (WodOptions), writing the .htaccess rules (HTAccess) and
 * stamping what those files were built from (RuntimeConfigFoundation). Full
 * generations return a GenerationResult with each stage's outcome.
 */
class RuntimeConfigGenerator
{
    /**
     *  Save config and wod-options, but do not update htaccess, only when
     *  capability results are already stored.
     *
     *  The foundation is intentionally not stamped here: only a full
     *  generation of both runtime config files may advance it (#694).
     *  No probes are run for a wod-only write. If none are stored, this
     *  refuses the save without writing an incomplete wod-options file -
     *  use saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded() when
     *  running probes is safe and a full generation may be performed.
     *
     *  Returns true only when the config was saved and the wod-options step
     *  completed. A false does not guarantee the config was left unchanged:
     *  the save can fail before writing it or after the config was saved.
     *
     *  @return boolean
     */
    public static function saveConfigurationAndWodOptionsFailIfNoCapabilityTests($config)
    {
        $capabilityTests = RuntimeConfigFoundation::getCapabilityTests($config);
        if (!RuntimeConfigFoundation::isCompleteCapabilityTests($capabilityTests)) {
            return false;
        }
        if (!(Config::saveConfiguration($config))) {
            return false;
        }
        return WodOptions::saveIfNeeded($config, $capabilityTests);
    }

    /**
     *  Save config and wod-options, running capability tests if none are
     *  stored.
     *
     *  WARNING: Running capability tests makes HTTP loopback requests (with
     * 10s timeouts each), which can hang or fail on some hosts and can break
     *  things. It must never be run while the plugin is being updated or in
     *  maintenance mode.
     *
     *  Contract note: this is a wod-only save when capability results are
     *  already stored, but when they are missing it escalates to a full
     *  generation via saveConfigurationAndHTAccess() (which also rewrites
     *  .htaccess and stamps the foundation). Escalation is required so the
     *  probes are persisted together with the rules and foundation; callers
     *  that must never update .htaccess should use
     *  saveConfigurationAndWodOptionsFailIfNoCapabilityTests() instead.
     *
     *  Returns true only when the config was saved and the wod-options step
     *  completed. A false does not guarantee the config was left unchanged:
     *  the save can fail before writing it or after the config was saved.
     *
     *  @return boolean
     */
    public static function saveConfigurationAndWodOptionsRunCapabilityTestsIfNeeded($config)
    {
        $capabilityTests = RuntimeConfigFoundation::getCapabilityTests($config);
        if (!RuntimeConfigFoundation::isCompleteCapabilityTests($capabilityTests)) {
            $result = self::saveConfigurationAndHTAccess($config);
            return $result->isFullSuccess();
        }
        if (!(Config::saveConfiguration($config))) {
            return false;
        }
        return WodOptions::saveIfNeeded($config, $capabilityTests);
    }

    /**
     * Regenerate config and .htaccess files
     *
     * It will only happen if a configuration has been stored. So the method is meant for updating - ie upon migration.
     * It updates:
     * - the stored configuration (database, #283) and the wod options file - and ensures that capability tests have been run
     * - autoloaded options (such as alter html options)
     * - .htaccess files (all)
     *
     * @return  GenerationResult|null   The full generation outcome, or null
     *                                  when there was no stored configuration
     *                                  to regenerate from or it could not be fixed.
     */
    public static function regenerateConfigAndHtaccessFiles() {
        $result = self::regenerateConfig(true);
        // A completed regeneration fulfils any pending post-migration
        // regeneration request, whichever path (next admin request or
        // the cron backstop) performed it (#683).
        $failed = ($result !== null && !$result->isFullSuccess());
        if (!$failed) {
            require_once dirname(__DIR__) . '/migrate/MigrationRegenerator.php';
            MigrationRegenerator::clearPendingRegeneration();
        }
        return $result;
    }

    /**
     * Regenerate config and .htaccess files
     *
     * It will only happen if a configuration has been stored. So the method is meant for updating - ie upon migration.
     * It updates:
     * - the stored configuration (database, #283) and the wod options file - and ensures that capability tests have been run
     * - autoloaded options (such as alter html options)
     * - .htaccess files - but only if needed due to configuration changes
     *
     * The runtime-config foundation gets a fresh stamp after both runtime
     * config files are written, so a regeneration also resolves drift (#659,
     * #694).
     *
     * @return  GenerationResult|null   The full generation outcome, or null
     *                                  when there was no stored configuration
     *                                  to regenerate from or it could not be fixed.
     */
    public static function regenerateConfig($forceRuleUpdating = false) {
        if (!Config::hasStoredConfig()) {
            return null;
        }
        $config = Config::loadConfig();
        $config = Config::fix($config, false);    // fix. We do not need examining if quality detection is working
        if ($config === false) {
            return null;
        }
        return self::saveConfigurationAndHTAccess($config, $forceRuleUpdating);
    }

    /**
     * Save config + wod-options + .htaccess in one full generation, then
     * stamp the runtime-config foundation if the runtime config files are
     * in their intended state and the stamp succeeded (#694).
     *
     * $rewriteRulesNeedsUpdate decides whether the capability probes are
     * re-run; the rules are always regenerated on this path.
     *
     * @return  GenerationResult
     */
    public static function saveConfigurationAndHTAccess($config, $forceRuleUpdating = false)
    {
        // Important to do this check before saving config, because the method
        // compares against existing config.

        if ($forceRuleUpdating) {
            $rewriteRulesNeedsUpdate = true;
        } else {
            $rewriteRulesNeedsUpdate = HTAccessRules::doesRewriteRulesNeedUpdate($config);
        }

        $result = new GenerationResult();
        $result->rewriteRulesNeededUpdate = $rewriteRulesNeedsUpdate;

        $capabilityTests = RuntimeConfigFoundation::getCapabilityTests($config);
        if ($capabilityTests === false || $rewriteRulesNeedsUpdate) {
            $capabilityTests = Config::runCapabilityTests();
        }
        $capabilityTests = self::completeCapabilityTests($capabilityTests);

        if (!Config::saveConfiguration($config)) {
            return $result;
        }
        $result->configSaved = true;
        if (!WodOptions::saveIfNeeded($config, $capabilityTests)) {
            return $result;
        }
        $result->wodOptionsSaved = true;

        $rulesResult = HTAccess::saveRules($config, false, $capabilityTests);
        $result->rulesResult = $rulesResult;
        $result->rulesSaved = !empty($rulesResult[0]);

        // Only advance the foundation after both runtime config files are in
        // their intended state. On failure the previous foundation stays,
        // so drift/outdated detection keeps seeing that the files were not
        // rebuilt (#694).
        if ($result->rulesSaved) {
            $result->foundationStamped = (bool) RuntimeConfigFoundation::stamp($capabilityTests);
        }

        return $result;
    }

    /**
     * Fill capability tests that older stored sets may not have run.
     *
     * The three historical keys (modHeaderWorking, canRunTestScriptInWOD,
     * canRunTestScriptInWOD2) plus any missing core probe key are resolved
     * here so the exact set stamped into the foundation is complete (#694).
     *
     * @param  array  $capTests
     *
     * @return array
     */
    private static function completeCapabilityTests($capTests)
    {
        if (!is_array($capTests)) {
            $capTests = [];
        }
        if (!array_key_exists('passThroughHeaderWorking', $capTests)) {
            $capTests['passThroughHeaderWorking'] = HTAccessCapabilityTestRunner::passThroughHeaderWorking();
        }
        if (!array_key_exists('passThroughEnvWorking', $capTests)) {
            $capTests['passThroughEnvWorking'] = HTAccessCapabilityTestRunner::passThroughEnvWorking();
        }
        if (!array_key_exists('modRewriteWorking', $capTests)) {
            $capTests['modRewriteWorking'] = HTAccessCapabilityTestRunner::modRewriteWorking();
        }
        if (!array_key_exists('modHeaderWorking', $capTests)) {
            $capTests['modHeaderWorking'] = HTAccessCapabilityTestRunner::modHeaderWorking();
        }
        if (!array_key_exists('canRunTestScriptInWOD', $capTests)) {
            $capTests['canRunTestScriptInWOD'] = HTAccessCapabilityTestRunner::canRunTestScriptInWOD();
        }
        if (!array_key_exists('canRunTestScriptInWOD2', $capTests)) {
            $capTests['canRunTestScriptInWOD2'] = HTAccessCapabilityTestRunner::canRunTestScriptInWOD2();
        }
        return $capTests;
    }
}
