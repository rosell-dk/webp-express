<?php

namespace WebPExpress\Migrations;

/**
 * One migration step in the pipeline (#683).
 *
 * Implementations mutate $ctx->config, declare regeneration needs
 * on the context, queue messages, and perform side effects that
 * are not config changes (creating folders, moving cache files,
 * scheduling tasks). They must not load or save the config, run
 * converter/capability tests, or touch runtime config files directly -
 * the runner persists and the finalizer regenerates.
 *
 * A step may declare `public $skipTo` to jump the version counter
 * past later steps (the historic migrate15/16 behaviour). The
 * runner advances the version only after the step returns and its
 * config changes have been persisted.
 */
interface MigrationStep
{
    public function up(MigrationContext $ctx);
}
