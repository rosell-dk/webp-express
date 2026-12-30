<?php

namespace WebPExpress\Migrations;

use \WebPExpress\Config;
use \WebPExpress\HTAccessCapabilityResults;
use \WebPExpress\MigrationRegenerator;

require_once __DIR__ . '/MigrationRegenerator.php';

/**
 * Applies the regeneration intents declared by migration steps (#683).
 *
 * Runs only after the whole migration chain completed successfully.
 * The wod-options file can be written right here when the capability
 * tests are already known; .htaccess regeneration (which may run
 * loopback capability tests) is always deferred to the pending
 * regeneration on a later request. If the wod-options write fails,
 * regeneration is requested as well.
 */
class MigrationFinalizer
{
    /**
     * @param  MigrationContext  $ctx
     * @param  callable|null     $writeWodOptions  Optional injectable writer
     *                                              (test seam). Receives the
     *                                              config, returns boolean.
     *
     * @return boolean  True when all declared intents were fulfilled
     *                  (no deferred regeneration needed), false when a
     *                  pending regeneration was requested.
     */
    public static function finalize(MigrationContext $ctx, $writeWodOptions = null)
    {
        if (!is_array($ctx->config)) {
            return true;
        }

        $capabilityTestsKnown = (HTAccessCapabilityResults::getStoredResults($ctx->config) !== false);

        $wodOptionsWritten = false;
        if ($ctx->needsWodOptionsRegeneration && $capabilityTestsKnown) {
            if (is_callable($writeWodOptions)) {
                $wodOptionsWritten = (bool) call_user_func($writeWodOptions, $ctx->config);
            } else {
                $wodOptions = Config::generateWodOptionsFromConfigObj($ctx->config);
                $wodOptionsWritten = Config::saveWodOptionsFile($wodOptions);
            }
        }

        $needsPendingRegeneration = (
            $ctx->needsHtaccessRegeneration ||
            ($ctx->needsWodOptionsRegeneration && (!$capabilityTestsKnown || !$wodOptionsWritten))
        );

        if ($needsPendingRegeneration) {
            $ctx->requestWodOptionsRegeneration();
            MigrationRegenerator::requestRegeneration();
            return false;
        }
        return true;
    }
}
