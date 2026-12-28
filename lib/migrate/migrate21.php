<?php

namespace WebPExpress;

use \WebPExpress\Config;
use \WebPExpress\FileHelper;
use \WebPExpress\Option;
use \WebPExpress\Paths;

function webpexpress_migrate21() {

    // Update migrate version right away to minimize risk of running the update twice in a multithreaded environment
    Option::updateOption('webp-express-migration-version', '21');

    // Todo 013 (#665): execute the deferred config-structure cleanup. The
    // save-time snapshot entries "document-root" and
    // "paths-used-in-htaccess" move from the config top level into the
    // "environment-when-config-was-saved" group, where they belong next
    // to the other save-time environment values.
    //
    // The values are moved, not re-stamped: the stored snapshots must keep
    // describing the actual last save, so that the platform-change check
    // (#659) can still detect drift that happened before this update.
    // (Migrations 19/20 schedule a regeneration right after, which stamps
    // fresh snapshots through the regular save funnel - the funnel now
    // writes only the new placement and unsets the legacy keys.)
    //
    // The move is idempotent: on a config already in the new placement
    // (or with no config file yet) nothing is written. On multisite with
    // per-site activation, several blogs share the one config file but
    // keep separate migration-version options - a repeat run here then
    // finds nothing to move.
    if (!Config::isConfigFileThere()) {
        return;
    }
    $config = FileHelper::loadJSONOptions(Paths::getConfigFileName());
    if (!is_array($config)) {
        // Corrupt or unreadable config - leave it alone here. The regular
        // load-and-fix paths already handle that case elsewhere.
        return;
    }
    $movedConfig = Config::moveLegacySnapshotKeysToEnvironmentGroup($config);
    if ($movedConfig != $config) {
        FileHelper::saveJSONOptions(Paths::getConfigFileName(), $movedConfig);
    }
}

webpexpress_migrate21();
