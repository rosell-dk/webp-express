<?php

namespace WebPExpress;

use \WebPExpress\FileHelper;
use \WebPExpress\Option;
use \WebPExpress\Paths;

/**
 *
 */

class PluginUninstall
{
    // The hook was registred in AdminInit
    public static function uninstall() {

        $optionsToDelete = [
            'webp-express-messages-pending',
            'webp-express-action-pending',
            'webp-express-state',
            'webp-express-version',
            'webp-express-activation-error',
            'webp-express-migration-version'
        ];
        foreach ($optionsToDelete as $i => $optionName) {
            Option::deleteOption($optionName);
        }

        // The main configuration (#283) is a site option - delete it
        // as such, so it is also removed when the plugin was activated
        // per-site on multisite (Option::deleteOption would only delete
        // the current blog's option then).
        if (function_exists('delete_site_option')) {
            delete_site_option('webp-express-config');
            delete_site_option('webp-express-config-hash');
            delete_site_option('webp-express-environment-snapshot');
            delete_site_option('webp-express-runtime-config-foundation');
            // Pre-rename name (#694, never shipped); clean up dev installs.
            delete_site_option('webp-express-generated-files-foundation');
            delete_site_option('webp-express-platform-change-event');
        }
        Option::deleteOption('webp-express-config-hash');

        // The pre-#668 autoloaded alter-html mirrors: delete from both
        // stores, in case leftovers exist on either.
        $mirrorsToDelete = [
            'webp-express-alter-html',
            'webp-express-alter-html-hooks',
            'webp-express-alter-html-replacement',
            'webp-express-alter-html-add-picturefill-js',
            'webp-express-alter-html-options',
        ];
        foreach ($mirrorsToDelete as $i => $optionName) {
            Option::deleteOption($optionName);
            if (function_exists('delete_site_option')) {
                delete_site_option($optionName);
            }
        }

        // remove content dir (config plus images plus htaccess-tests)
        FileHelper::rrmdir(Paths::getWebPExpressContentDirAbs());
    }
}
