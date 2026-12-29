<?php

namespace WebPExpress\Migrations\Steps;

use \WebPExpress\FileHelper;
use \WebPExpress\Migrations\MigrationContext;
use \WebPExpress\Migrations\MigrationStep;
use \WebPExpress\Paths;
use \WebPExpress\PathHelper;

/**
 * Fix the cache directory structure (issue #96 fallout): files
 * under doc-root* folders are moved under doc-root/.
 */
class Migrate3 implements MigrationStep
{
    public function up(MigrationContext $ctx)
    {
        $dirs = glob(PathHelper::canonicalize(Paths::getCacheDirAbs()) . '/doc-root*');
        if (!is_array($dirs)) {
            $dirs = [];
        }

        $atLeastOneFileMustBeMoved = false;
        $failedMovingAtLeastOneFile = false;
        $failedRemovingAtLeastOneDir = false;

        foreach ($dirs as $dir) {
            if (preg_match('/\/doc-root$/i', $dir)) {
                // do not process the "doc-root" dir
                continue;
            }

            $failedMovingInThisDir = false;
            $files = $this->globRecursive($dir . '/*.webp');
            foreach ($files as $file) {
                $atLeastOneFileMustBeMoved = true;
                $newName = preg_replace('/\/doc-root(.*)$/', '/doc-root/$1', $file);
                $dirName = FileHelper::dirName($newName);
                if (!file_exists($dirName)) {
                    mkdir($dirName, 0775, true);
                }
                if (!@rename($file, $newName)) {
                    $failedMovingInThisDir = true;
                    $failedMovingAtLeastOneFile = true;
                }
            }

            // Never delete the legacy folder while it still holds files
            // that failed to move.
            if (!$failedMovingInThisDir && !FileHelper::rrmdir($dir)) {
                $failedRemovingAtLeastOneDir = true;
            }
        }

        if ($atLeastOneFileMustBeMoved && ($failedMovingAtLeastOneFile || $failedRemovingAtLeastOneDir)) {
            $ctx->addMessage(
                'warning',
                'A minor bug caused the cache directory structure to be wrong on your system ' .
                '(<a href="https://github.com/rosell-dk/webp-express/issues/96" target="_blank">issue #96</a>). ' .
                'The bug has been fixed, but unfortunately the file permissions does not allow WebP Convert to clean up the file structure. ' .
                'To clean up manually, delete all folders in your wp-content/webp-express/webp-images folder beginning with "doc-root" (but not the "doc-root" folder itself)'
            );
        }
    }

    private function globRecursive($pattern, $flags = 0)
    {
        $files = glob($pattern, $flags);
        if (!is_array($files)) {
            $files = [];
        }

        $dirs = glob(dirname($pattern) . '/*', GLOB_ONLYDIR | GLOB_NOSORT);
        if (!is_array($dirs)) {
            $dirs = [];
        }
        foreach ($dirs as $dir) {
            $files = array_merge($files, $this->globRecursive($dir . '/' . basename($pattern), $flags));
        }

        return $files;
    }
}
