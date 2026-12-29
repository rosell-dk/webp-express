<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Option;
use \WebPExpress\Paths;

/**
 * 0.5.0: create the webp-express folders and build the first
 * configuration from the legacy 0.x options.
 */
class Migrate1 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        if (!$this->createFolders($ctx)) {
            $ctx->abort();
            return;
        }
        $config = $this->migrateOptions();
        if ($config === false) {
            $ctx->abort();
            return;
        }

        $ctx->config = $config;
        // The wod-options file is created from the new config
        $ctx->requestWodOptionsRegeneration();

        // Do not remove the legacy options or old images until the runner
        // has persisted the new config: if the write fails, a retry must
        // still find the source values.
        $ctx->afterPersist(function () {
            $this->deleteOldOptions();
            $this->deleteOldWebPImages();
        });
    }

    private function createFolders(MigrationContext $ctx)
    {
        if (!Paths::createContentDirIfMissing()) {
            $ctx->addMessage(
                'error',
                'For migration to 0.5.0, WebP Express needs to create a directory "webp-express" under your wp-content folder, but does not have permission to do so.<br>' .
                    'Please create the folder manually, or change the file permissions of your wp-content folder.'
            );
            return false;
        }
        if (!Paths::createConfigDirIfMissing()) {
            $ctx->addMessage(
                'error',
                'For migration to 0.5.0, WebP Express needs to create a directory "webp-express/config" under your wp-content folder, but does not have permission to do so.<br>' .
                    'Please create the folder manually, or change the file permissions.'
            );
            return false;
        }
        if (!Paths::createCacheDirIfMissing()) {
            $ctx->addMessage(
                'error',
                'For migration to 0.5.0, WebP Express needs to create a directory "webp-express/webp-images" under your wp-content folder, but does not have permission to do so.<br>' .
                    'Please create the folder manually, or change the file permissions.'
            );
            return false;
        }
        return true;
    }

    private function migrateOptions()
    {
        $converters = json_decode(Option::getOption('webp_express_converters', '[]'), true);
        if (!is_array($converters)) {
            $converters = [];
        }
        foreach ($converters as &$converter) {
            unset($converter['id']);
        }

        $options = [
            'image-types' => intval(Option::getOption('webp_express_image_types_to_convert', 1)),
            'max-quality' => intval(Option::getOption('webp_express_max_quality', 80)),
            'fail' => Option::getOption('webp_express_failure_response', 'original'),
            'converters' => $converters,
            'forward-query-string' => true
        ];
        if ($options['max-quality'] == 0) {
            $options['max-quality'] = 80;
            if ($options['image-types'] == 0) {
                $options['image-types'] = 1;
            }
        }
        if ($options['converters'] == null) {
            $options['converters'] = [];
        }

        return $options;
    }

    private function deleteOldOptions()
    {
        $optionsToDelete = [
            'webp_express_max_quality',
            'webp_express_image_types_to_convert',
            'webp_express_failure_response',
            'webp_express_converters',
            'webp-express-inserted-rules-ok',
            'webp-express-configured',
            'webp-express-pending-messages',
            'webp-express-just-activated',
            'webp-express-message-pending',
            'webp-express-failed-inserting-rules',
            'webp-express-deactivate',
            'webp_express_fail_action',
            'webp_express_method',
            'webp_express_quality'
        ];
        foreach ($optionsToDelete as $optionName) {
            Option::deleteOption($optionName);
        }
    }

    private function rrmdir($dir)
    {
        if (@is_dir($dir)) {
            $objects = @scandir($dir);
            foreach ($objects as $object) {
                if ($object != "." && $object != "..") {
                    $file = $dir . "/" . $object;
                    if (@is_dir($file)) {
                        $this->rrmdir($file);
                    } else {
                        @unlink($file);
                    }
                }
            }
            @rmdir($dir);
        }
    }

    private function deleteOldWebPImages()
    {
        $upload_dir = wp_upload_dir();
        $destinationRoot = trailingslashit($upload_dir['basedir']) . 'webp-express';
        $this->rrmdir($destinationRoot);
    }
}
