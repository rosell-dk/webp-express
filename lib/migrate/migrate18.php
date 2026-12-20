<?php

namespace WebPExpress;

use \WebPExpress\Config;
use \WebPExpress\ConvertersHelper;
use \WebPExpress\Option;

require_once __DIR__ . '/GdLosslessNotice.php';

function webpexpress_migrate18() {

    // Update migrate version right away to minimize risk of running the update twice in a multithreaded environment
    Option::updateOption('webp-express-migration-version', '18');

    // Only queue the notice when Gd is actually in use and can encode lossless.
    // The message itself re-evaluates the more specific conditions when rendered.
    if (!GdLosslessNotice::gdSupportsLossless()) {
        return;
    }
    $config = Config::loadConfigAndFix(false);
    if (!in_array('gd', ConvertersHelper::getActiveConverterIds($config))) {
        return;
    }

    DismissableGlobalMessages::addDismissableMessage(GdLosslessNotice::MESSAGE_ID);
}

webpexpress_migrate18();
