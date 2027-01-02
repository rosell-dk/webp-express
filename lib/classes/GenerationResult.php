<?php

namespace WebPExpress;

/**
 * Explicit outcome of a full generated-files generation (#698).
 *
 * A full generation saves the database configuration, puts the
 * wod-options side in its intended state, writes the .htaccess rules
 * and stamps the generated-files foundation. Each step has its own
 * field so callers never infer one step's success from another; later
 * stages stay false when an earlier stage fails.
 *
 * The raw HTAccess::saveRules() tuple is carried as detail for messages
 * only; rulesSaved is the authoritative outcome of the rules step.
 */
class GenerationResult
{
    /**
     * @var boolean  Whether the main configuration was persisted.
     */
    public $configSaved = false;

    /**
     * @var boolean  Whether the wod-options step completed (file written,
     *               or not needed / removed best-effort).
     */
    public $wodOptionsSaved = false;

    /**
     * @var boolean  Whether the rewrite rules were considered in need of
     *               an update for this save (forces capability probes).
     *               Rules are written on this path either way.
     */
    public $rewriteRulesNeededUpdate = false;

    /**
     * @var boolean  Whether writing the rewrite rules succeeded.
     */
    public $rulesSaved = false;

    /**
     * @var boolean  Whether the generated-files foundation was stamped.
     */
    public $foundationStamped = false;

    /**
     * @var array|null  Raw HTAccess::saveRules() detail, or null when the
     *                  rules step was not attempted.
     */
    public $rulesResult = null;

    /**
     * Did every generation stage succeed?
     *
     * @return boolean
     */
    public function isFullSuccess()
    {
        return (
            $this->configSaved &&
            $this->wodOptionsSaved &&
            $this->rulesSaved &&
            $this->foundationStamped
        );
    }

    /**
     * The first stage that did not succeed, or null on full success.
     *
     * @return string|null  'config', 'wod-options', 'rules', 'foundation' or null
     */
    public function failedStage()
    {
        if (!$this->configSaved) {
            return 'config';
        }
        if (!$this->wodOptionsSaved) {
            return 'wod-options';
        }
        if (!$this->rulesSaved) {
            return 'rules';
        }
        if (!$this->foundationStamped) {
            return 'foundation';
        }
        return null;
    }
}
