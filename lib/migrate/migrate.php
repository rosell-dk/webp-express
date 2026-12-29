<?php

use \WebPExpress\Config;
use \WebPExpress\Messenger;
use \WebPExpress\MigrationRegenerator;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Option;
use \WebPExpress\State;

require_once __DIR__ . '/MigrationRegenerator.php';

/*
In 0.4.0, we had a 'webp-express-configured' option.
As long as there are still users on 0.4 or below, we must do the following:
*/
if (Option::getOption('webp-express-configured', false)) {
    State::setState('configured', true);
}

/*
In 0.1, we did not have the 'webp-express-configured' option.
To determine if WebP Express was configured in 0.1, we can test the (Now obsolete) webp_express_converters option
As long as there are still users on 0.1, we must do the following:
*/
if (!Option::getOption('webp-express-configured', false)) {
    if (!is_null(Option::getOption('webp_express_converters', null))) {
        State::setState('configured', true);
    }
}

if (!(State::getState('configured', false))) {
    // Options has never has been saved, so no migration is needed.
    // We can set migrate-version to current
    Option::updateOption('webp-express-migration-version', WEBPEXPRESS_MIGRATION_VERSION);
} else {

    $storedMigrationVersion = intval(Option::getOption('webp-express-migration-version', 0));

    if ($storedMigrationVersion > WEBPEXPRESS_MIGRATION_VERSION) {
        // Development installs that ran a since-renumbered migration
        // (#683): clamp, so we do not re-include this file on every load.
        Option::updateOption('webp-express-migration-version', WEBPEXPRESS_MIGRATION_VERSION);
        $storedMigrationVersion = WEBPEXPRESS_MIGRATION_VERSION;
    }

    if ($storedMigrationVersion < WEBPEXPRESS_MIGRATION_VERSION) {
        // #683: migrate the config to the database before any numbered
        // migration runs, so every config-touching step - regardless of
        // the version upgrading from - works on the database copy.
        // No-op when there is no legacy config file yet (migrate1
        // creates the config, through the pipeline persist, in the database).
        require_once __DIR__ . '/ConfigToDatabaseMigrator.php';
        \WebPExpress\Migrations\ConfigToDatabaseMigrator::ensureConfigMigratedToDatabase();
    }

    // Load the config once. Steps mutate this copy; the runner persists
    // it after every step, so a crashed chain resumes from the last
    // completed step. False when there is no config yet (migrate1).
    //
    // Migrate4 must see the raw config: historically it loaded via
    // Config::loadConfig() (not loadConfigAndFix), and Config::fix()
    // would apply the default operation mode and overwrite a legacy
    // non-"original" failure response before Migrate4 could detect it
    // and move the config to "tweaked" mode. From Migrate5 onward,
    // every historical migration loaded with loadConfigAndFix(false),
    // so the config is fixed before the first step when upgrading from
    // version 4+, and after every step from Migrate4 onward (#683).
    $loadedConfig = Config::loadConfig();
    $ctx = new MigrationContext(($loadedConfig === false) ? false : $loadedConfig);
    if ($storedMigrationVersion >= 4) {
        $ctx->fixConfig();
    }

    $targetMigrationVersion = intval(WEBPEXPRESS_MIGRATION_VERSION);
    $stepNumber = $storedMigrationVersion + 1;
    while ($stepNumber <= $targetMigrationVersion) {
        $stepClass = '\WebPExpress\Migrations\Steps\Migrate' . $stepNumber;
        if (!class_exists($stepClass)) {
            break;
        }
        $step = new $stepClass();

        $step->up($ctx);

        // Fix the config after Migrate4 onward, and before persisting,
        // so a 0.x-created raw config gets defaults before Migrate5 and
        // operation-mode changes made by a step take effect for the
        // next step and the finalizer (#683).
        if ($stepNumber >= 4) {
            $ctx->fixConfig();
        }

        // Deliver the step's queued messages (#683). Steps only queue
        // notices that remain relevant after updating, so no filtering
        // is needed here.
        $ctx->flushMessages();

        if ($ctx->abortRequested) {
            break;
        }

        // Persist this step's config changes before advancing the
        // version, so a crash resumes after this step. The persist
        // is a plain database write: no .htaccess, no wod-options,
        // no capability tests (see MigrationContext::saveConfig()).
        if (is_array($ctx->config) && !$ctx->saveConfig()) {
            Messenger::addMessage(
                'error',
                'WebP Express failed migrating its configuration. Probably you need to grant write permissions in your wp-content folder.'
            );
            break;
        }

        $nextStepNumber = (isset($step->skipTo) ? intval($step->skipTo) : $stepNumber) + 1;
        Option::updateOption('webp-express-migration-version', strval($nextStepNumber - 1));
        $stepNumber = $nextStepNumber;
    }

    // Finalizer (#683): regenerate what the steps declared they
    // changed, exactly once. wod-options is a plain file write and
    // can happen here when the capability tests are already known;
    // .htaccess regeneration (which may need loopback capability
    // tests) is deferred to the pending regeneration on a later
    // request - never in the migration request itself.
    if (is_array($ctx->config)) {
        $capabilityTestsKnown = isset($ctx->config['base-htaccess-on-these-capability-tests']);
        if ($ctx->needsWodOptionsRegeneration && $capabilityTestsKnown) {
            $wodOptions = Config::generateWodOptionsFromConfigObj($ctx->config);
            Config::saveWodOptionsFile($wodOptions);
        }
        if ($ctx->needsHtaccessRegeneration || ($ctx->needsWodOptionsRegeneration && !$capabilityTestsKnown)) {
            $ctx->requestWodOptionsRegeneration();
            MigrationRegenerator::requestRegeneration();
        }
    }
}
