<?php

namespace WebPExpress\Migrations;

use \WebPExpress\Config;
use \WebPExpress\DismissableGlobalMessages;
use \WebPExpress\Migrations\ConfigToDatabaseMigrator;
use \WebPExpress\DismissableMessages;
use \WebPExpress\Messenger;
use \WebPExpress\State;

/**
 * Shared state for one run of the migration pipeline (#683).
 *
 * The runner loads the configuration once (with a migration-safe
 * fix: defaults merged, but no quality detection and no capability
 * tests - those do HTTP loopback probes and have no place in an
 * upgrade request) and hands it to each step. Steps mutate
 * $config and declare what the finalizer must regenerate:
 *
 * - needsHtaccessRegeneration: .htaccess rules must be rewritten
 * - needsWodOptionsRegeneration: wod-options.json must be rewritten
 *
 * Steps never load or save the config themselves, and never touch
 * runtime config files directly. The runner persists the config after
 * every step (see saveConfig()), so a crashed chain resumes from
 * the last completed step with its changes intact.
 */
class MigrationContext
{
    /** @var array|false  The config being migrated (false when none exists yet) */
    public $config;

    /** @var array  Queued messages: [['level' => ..., 'message' => ...], ...] */
    private $messages = [];

    /** @var array  Queued dismissable message ids */
    private $dismissableMessageIds = [];

    /** @var array  Queued dismissable global message ids */
    private $dismissableGlobalMessageIds = [];

    /** @var array  Callables run only after a successful config persist */
    private $postPersistActions = [];

    /** @var boolean  Set by steps whose changes affect the .htaccess rules */
    public $needsHtaccessRegeneration = false;

    /** @var boolean  Set by steps whose changes affect wod-options.json */
    public $needsWodOptionsRegeneration = false;

    /** @var boolean  Steps set this to stop the chain without persisting (e.g. migrate1 folder creation failed) */
    public $abortRequested = false;

    public function __construct($config)
    {
        $this->config = $config;
    }

    public function requestHtaccessRegeneration()
    {
        $this->needsHtaccessRegeneration = true;
    }

    public function requestWodOptionsRegeneration()
    {
        $this->needsWodOptionsRegeneration = true;
    }

    public function abort()
    {
        $this->abortRequested = true;
    }

    /**
     * Queue a message for the user. Steps queue through the context
     * instead of calling Messenger directly; the runner flushes
     * after the step (see flushMessages()).
     */
    public function addMessage($level, $msg)
    {
        $this->messages[] = ['level' => $level, 'message' => $msg];
    }

    public function addDismissableMessage($id)
    {
        $this->dismissableMessageIds[] = $id;
    }

    public function addGlobalDismissableMessage($id)
    {
        $this->dismissableGlobalMessageIds[] = $id;
    }

    /**
     * Deliver all queued messages and dismissable notices. Steps only
     * queue notices that remain relevant after updating (#683), so
     * nothing is filtered here.
     */
    public function flushMessages()
    {
        foreach ($this->messages as $entry) {
            Messenger::addMessage($entry['level'], $entry['message']);
        }
        $this->messages = [];

        foreach ($this->dismissableMessageIds as $id) {
            DismissableMessages::addDismissableMessage($id);
        }
        foreach ($this->dismissableGlobalMessageIds as $id) {
            DismissableGlobalMessages::addDismissableMessage($id);
        }
        $this->dismissableMessageIds = [];
        $this->dismissableGlobalMessageIds = [];
    }

    /**
     * Apply the migration-safe Config::fix() to the config: defaults
     * are merged and the operation mode is applied, without quality
     * detection or capability tests (those do HTTP loopback probes
     * and have no place in an upgrade request).
     */
    public function fixConfig()
    {
        if (!is_array($this->config)) {
            return;
        }
        $this->config = Config::fix($this->config, false, true);
    }

    /**
     * Queue an action to run only after the config has been persisted
     * successfully (e.g. deleting legacy options that a step consumed).
     */
    public function afterPersist($action)
    {
        if (is_callable($action)) {
            $this->postPersistActions[] = $action;
        }
    }

    /**
     * Run and clear the queued post-persist actions. Called by the
     * runner only after saveConfig() succeeded.
     */
    public function runPostPersistActions()
    {
        $actions = $this->postPersistActions;
        $this->postPersistActions = [];
        foreach ($actions as $action) {
            call_user_func($action, $this);
        }
    }

    /**
     * Persist the config as currently mutated. Lightweight by
     * design: database write only - no .htaccess, no wod-options,
     * no capability tests are run, and the runtime-config foundation is
     * not re-stamped (it describes when the runtime config files were last
     * written, which a config-only save must not claim). Any legacy
     * snapshot/capability payload still carried by the config is
     * moved into the foundation option first, so the config stored
     * here never contains machine state (#694).
     *
     * @return boolean
     */
    public function saveConfig()
    {
        if (!is_array($this->config)) {
            return false;
        }
        $config = $this->config;
        require_once __DIR__ . '/ConfigToDatabaseMigrator.php';
        if (!ConfigToDatabaseMigrator::extractConfigStateToOptions($config)) {
            return false;
        }
        $success = Config::saveConfigToDatabase($config);
        if ($success) {
            State::setState('configured', true);
            $this->config = $config;
        }
        return $success;
    }
}
