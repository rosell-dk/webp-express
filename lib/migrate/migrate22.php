<?php

namespace WebPExpress;

use \WebPExpress\Config;
use \WebPExpress\FileHelper;
use \WebPExpress\Option;
use \WebPExpress\Paths;

function webpexpress_migrate22() {

    // Update migrate version right away to minimize risk of running the update twice in a multithreaded environment
    Option::updateOption('webp-express-migration-version', '22');

    // Todo 014 (#283): the main configuration moves from the randomized
    // config file to the "webp-express-config" site option. This
    // migration copies the legacy file config into the database, values
    // preserved verbatim (placement normalized for safety - migration 21
    // has usually just done that in the same run).
    //
    // The legacy file is deliberately left in place for now: it is the
    // dormant fallback for a downgrade to 0.25.x, and a migration in
    // 0.27.0 removes it once DB storage has proven itself. The direct
    // 0.25.19 -> 0.27.0 upgrade runs this same migration from the 0.27.0
    // codebase (followed by the deletion), in one request.
    if (Config::loadConfigFromDatabase() !== false) {
        // Already in the database (fresh 0.26.0 install that saved
        // before this migration ran, or a repeat run).
        return;
    }

    // A pre-CVE-2025-11379 install may still carry the predictable
    // filenames - rename them to the randomized ones first.
    Config::checkAndMigrateConfigIfNeeded();

    $configFile = Paths::getConfigFileName();
    if (!file_exists($configFile)) {
        return;
    }
    $config = FileHelper::loadJSONOptions($configFile);
    if (!is_array($config)) {
        // Corrupt or unreadable - leave it alone here. The regular
        // load-and-fix paths already handle that case elsewhere.
        return;
    }
    $config = Config::moveLegacySnapshotKeysToEnvironmentGroup($config);
    Config::saveConfigToDatabase($config);
}

webpexpress_migrate22();
