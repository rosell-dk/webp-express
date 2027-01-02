<?php

namespace WebPExpress;

use \WebPExpress\FileHelper;
use \WebPExpress\PathHelper;
use \WebPExpress\Paths;

class CacheMover
{

    public static function getUploadFolder($destinationFolder)
    {
        switch ($destinationFolder) {
            case 'mingled':
                return Paths::getUploadDirAbs();
            case 'separate':
                return Paths::getCacheDirAbs() . '/doc-root/' . Paths::getUploadDirRel();
        }
    }

    /**
     *  Sets permission, uid and gid of all subfolders/files of a dir to same as the dir
     *  (but for files, do not set executable flag)
     */
    public static function chmodFixSubDirs($dir, $alsoSetOnDirs)
    {
        $dirPerm = FileHelper::filePermWithFallback($dir, 0775);
        $filePerm = $dirPerm & 0666;        // set executable flags to 0
        /*echo 'dir:' . $dir . "\n";
        echo 'Dir perm:' . FileHelper::humanReadableFilePerm($dirPerm) . "\n";
        echo 'File perm:' . FileHelper::humanReadableFilePerm($filePerm) . "\n";*/
        //return;

        $stat = @stat($dir);
        $uid = null;
        $gid = null;
        if ($stat !== false) {
            if (isset($stat['uid'])) {
                $uid = $stat['uid'];
            }
            if (isset($stat['gid'])) {
                $uid = $stat['gid'];
            }
        }
        FileHelper::chmod_r($dir, $dirPerm, $filePerm, $uid, $gid, '#\.webp$#', ($alsoSetOnDirs ? null : '#^$#'));
    }

    public static function getDestinationFolderForImageRoot($config, $imageRootId)
    {
        return Paths::getCacheDirForImageRoot($config['destination-folder'], $config['destination-structure'], $imageRootId);
    }

    /**
     *  Move cache because of change in options.
     *  If structure is unchanged, only move the upload folder
     *  Only move those that has an original
     *  Only move those that can be moved.
     *  @return [$numFilesMoved, $numFilesFailedMoving]
     */
    public static function move($newConfig, $oldConfig)
    {
        if (!Paths::canUseDocRootForStructuringCacheDir()) {
            if (($oldConfig['destination-structure'] == 'doc-root') || ($newConfig['destination-structure'] == 'doc-root')) {
                // The document root is not available, so the doc-root cache layout
                // cannot be located the usual way (that requires calculating
                // rel-paths from the document root). This happens when the
                // document root once was available but now is not.
                // But when moving FROM the doc-root layout to image-roots - which
                // is what the platform-change recovery does - the old config
                // carries the save-time image-root definitions, so the doc-root
                // cache folders can still be located (#659).
                if (
                    ($oldConfig['destination-structure'] == 'doc-root') &&
                    ($newConfig['destination-structure'] == 'image-roots')
                ) {
                    return self::moveFromDocRootLayout($newConfig, $oldConfig);
                }
                return [0, 0];
            }
        }

        $changeStructure = ($newConfig['destination-structure'] != $oldConfig['destination-structure']);

        if ($changeStructure) {
            $rootIds = Paths::getImageRootIds();
        } else {
            $rootIds = ['uploads'];
        }

        $numFilesMovedTotal = 0;
        $numFilesFailedMovingTotal = 0;
        foreach ($rootIds as $rootId) {

            $isUploadsMingled = (($newConfig['destination-folder'] == 'mingled') && ($rootId == 'uploads'));

            $fromDir = self::getDestinationFolderForImageRoot($oldConfig, $rootId);
            $fromExt = $oldConfig['destination-extension'];

            $toDir = self::getDestinationFolderForImageRoot($newConfig, $rootId);
            $toExt = $newConfig['destination-extension'];

            $srcDir = Paths::getAbsDirById($rootId);

            list($numFilesMoved, $numFilesFailedMoving) = self::moveRecursively($fromDir, $toDir, $srcDir, $fromExt, $toExt);
            if (!$isUploadsMingled) {
                FileHelper::removeEmptySubFolders($fromDir);
            }

            $numFilesMovedTotal += $numFilesMoved;
            $numFilesFailedMovingTotal += $numFilesFailedMoving;

            $chmodFixFoldersToo = !$isUploadsMingled;
            self::chmodFixSubDirs($toDir, $chmodFixFoldersToo);
        }
        return [$numFilesMovedTotal, $numFilesFailedMovingTotal];
/*
        $fromDir = self::getUploadFolder($oldConfig['destination-folder']);
        $fromExt = $oldConfig['destination-extension'];

        $toDir = self::getUploadFolder($newConfig['destination-folder']);
        $toExt = $newConfig['destination-extension'];

        $srcDir = self::getUploadFolder('mingled');

        $result = self::moveRecursively($fromDir, $toDir, $srcDir, $fromExt, $toExt);
        self::chmodFixSubDirs($toDir, ($newConfig['destination-folder'] == 'separate'));
        */

        //return $result;

        // for testing!
        /*
        $fromDir = self::getUploadFolder('mingled');    // separate | mingled
        $toDir = self::getUploadFolder('mingled');
        $fromExt = 'set';       // set | append
        $toExt = 'append';

        echo '<pre>';
        echo 'from: ' . $fromDir . '<br>';
        echo 'to: ' . $toDir . '<br>';
        echo 'ext:' . $fromExt . ' => ' . $toExt . '<br>';
        echo '</pre>';*/

        //error_log('move to:' . $toDir . ' ( ' . (file_exists($toDir) ? 'exists' : 'does not exist ') . ')');

        //self::moveRecursively($toDir, $fromDir, $srcDir, $fromExt, $toExt);
    }

    /**
     * Move cache from the doc-root layout to the image-roots layout, in the
     * situation where the document root is no longer usable (#659).
     *
     * The "from" folders cannot be located with the current document root
     * (that is why the ordinary move() refuses). Instead, the save-time
     * image-root definitions are used: when the doc-root structure was in
     * use, every definition carries its rel-path from the document root (or,
     * for legacy abs-path-only definitions, it can be derived from the
     * save-time document root), and the doc-root cache folder of a root is
     * [cache root]/doc-root/[that rel-path] (#696).
     *
     * @param  array  $newConfig   destination-structure: image-roots
     * @param  array  $oldConfig   destination-structure: doc-root
     *
     * @return  array  [$numFilesMoved, $numFilesFailedMoving]
     */
    public static function moveFromDocRootLayout($newConfig, $oldConfig) {
        $storedSnapshot = EnvironmentSnapshot::getStoredSnapshot($oldConfig);
        if (
            $storedSnapshot === false ||
            !isset($storedSnapshot['image-roots']) ||
            !is_array($storedSnapshot['image-roots'])
        ) {
            // The config predates the environment snapshot - the doc-root
            // cache folders cannot be located. The old files are left where
            // they are (they are simply not used anymore).
            error_log(
                'WebP Express: could not move the converted webp files after the destination structure change - ' .
                'the configuration predates the environment snapshot (re-save settings to get a fresh snapshot).'
            );
            return [0, 0];
        }
        $storedDefs = $storedSnapshot['image-roots'];
        $storedDocumentRoot = isset($storedSnapshot['document-root'])
            ? $storedSnapshot['document-root']
            : null;

        $numFilesMovedTotal = 0;
        $numFilesFailedMovingTotal = 0;
        foreach ($storedDefs as $storedDef) {
            if (!is_array($storedDef) || !isset($storedDef['id'])) {
                continue;
            }
            $relPath = ImageRoot::getRelPathFromDef($storedDef, $storedDocumentRoot);
            if ($relPath === null) {
                // without the save-time rel-path (or a document root to derive
                // it from), the doc-root cache folder of this root cannot be
                // located. Skip it (its old files are left behind, unused)
                continue;
            }
            $rootId = $storedDef['id'];

            $isUploadsMingled = (($newConfig['destination-folder'] == 'mingled') && ($rootId == 'uploads'));

            $fromDir = Paths::getCacheDirAbs() . '/doc-root/' . $relPath;
            $fromExt = $oldConfig['destination-extension'];

            $toDir = self::getDestinationFolderForImageRoot($newConfig, $rootId);
            $toExt = $newConfig['destination-extension'];

            $srcDir = Paths::getAbsDirById($rootId);

            list($numFilesMoved, $numFilesFailedMoving) = self::moveRecursively($fromDir, $toDir, $srcDir, $fromExt, $toExt);
            if (!$isUploadsMingled) {
                FileHelper::removeEmptySubFolders($fromDir);
            }

            $numFilesMovedTotal += $numFilesMoved;
            $numFilesFailedMovingTotal += $numFilesFailedMoving;

            self::chmodFixSubDirs($toDir, !$isUploadsMingled);
        }
        return [$numFilesMovedTotal, $numFilesFailedMovingTotal];
    }

    /**
     *  @return [$numFilesMoved, $numFilesFailedMoving]
     */
    public static function moveRecursively($fromDir, $toDir, $srcDir, $fromExt, $toExt)
    {
        if (!@is_dir($fromDir)) {
            return [0, 0];
        }
        if (!@file_exists($toDir)) {
            // Note: 0777 is default. Default umask is 0022, so the default result is 0755
            if (!@mkdir($toDir, 0777, true)) {
                return [0, 0];
            }
        }

        $numFilesMoved = 0;
        $numFilesFailedMoving = 0;

        //$filenames = @scandir($fromDir);
        $fileIterator = new \FilesystemIterator($fromDir);

        //foreach ($filenames as $filename) {
        while ($fileIterator->valid()) {
            $filename = $fileIterator->getFilename();

            if (($filename != ".") && ($filename != "..")) {
                //$filePerm = FileHelper::filePermWithFallback($filename, 0777);

                if (@is_dir($fromDir . "/" . $filename)) {
                    list($r1, $r2) = self::moveRecursively($fromDir . "/" . $filename, $toDir . "/" . $filename, $srcDir . "/" . $filename, $fromExt, $toExt);
                    $numFilesMoved += $r1;
                    $numFilesFailedMoving += $r2;

                    // Remove dir, if its empty. But do not remove dirs in srcDir
                    if ($fromDir != $srcDir) {
                        $fileIterator2 = new \FilesystemIterator($fromDir . "/" . $filename);
                        $dirEmpty = !$fileIterator2->valid();
                        if ($dirEmpty) {
                            @rmdir($fromDir . "/" . $filename);
                        }
                    }
                } else {
                    // its a file.
                    // check if its a webp
                    if (strpos($filename, '.webp', strlen($filename) - 5) !== false) {

                        $filenameWithoutWebp = substr($filename, 0, strlen($filename) - 5);
                        $srcFilePathWithoutWebp = $srcDir . "/" . $filenameWithoutWebp;

                        // check if a corresponding source file exists
                        $newFilename = null;
                        if (($fromExt == 'append') && (@file_exists($srcFilePathWithoutWebp))) {
                            if ($toExt == 'append') {
                                $newFilename = $filename;
                            } else {
                                // remove ".jpg" part of filename (or ".png")
                                $newFilename = preg_replace("/\.(jpe?g|png)\.webp$/", '.webp', $filename);
                            }
                        } elseif ($fromExt == 'set') {
                            if ($toExt == 'set') {
                                if (
                                    @file_exists($srcFilePathWithoutWebp . ".jpg") ||
                                    @file_exists($srcFilePathWithoutWebp . ".jpeg") ||
                                    @file_exists($srcFilePathWithoutWebp . ".png")
                                ) {
                                    $newFilename = $filename;
                                }
                            } else {
                                // append
                                if (@file_exists($srcFilePathWithoutWebp . ".jpg")) {
                                    $newFilename = $filenameWithoutWebp . ".jpg.webp";
                                } elseif (@file_exists($srcFilePathWithoutWebp . ".jpeg")) {
                                    $newFilename = $filenameWithoutWebp . ".jpeg.webp";
                                } elseif (@file_exists($srcFilePathWithoutWebp . ".png")) {
                                    $newFilename = $filenameWithoutWebp . ".png.webp";
                                }
                            }
                        }

                        if ($newFilename !== null) {
                            //echo 'moving to: ' . $toDir . '/' .$newFilename . "<br>";
                            $toFilename = $toDir . "/" . $newFilename;
                            if (@rename($fromDir . "/" . $filename, $toFilename)) {
                                $numFilesMoved++;
                            } else {
                                $numFilesFailedMoving++;
                            }
                        }
                    }
                }
            }
            $fileIterator->next();
        }
        return [$numFilesMoved, $numFilesFailedMoving];
    }

}
