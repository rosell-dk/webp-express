<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\EnvironmentCheck;

/**
 * Drift recovery decisions and recovery-flag handling.
 *
 * The pure snapshot comparison is covered by EnvironmentSnapshotTest.
 */
class EnvironmentCheckTest extends TestCase
{
    // ------------------------------------------------------------------
    //  The structure flip decision
    // ------------------------------------------------------------------

    public function testShouldFlipToImageRootsWhenDocRootStoppedCooperating()
    {
        $config = ['destination-structure' => 'doc-root'];

        $this->assertTrue(EnvironmentCheck::shouldFlipToImageRoots($config, false));
    }

    public function testShouldNotFlipWhenDocRootStillWorks()
    {
        $config = ['destination-structure' => 'doc-root'];

        $this->assertFalse(EnvironmentCheck::shouldFlipToImageRoots($config, true));
    }

    public function testShouldNotFlipWhenAlreadyImageRoots()
    {
        // Only the doc-root -> image-roots direction is ever taken
        // automatically - going the other way is an admin decision.
        $config = ['destination-structure' => 'image-roots'];

        $this->assertFalse(EnvironmentCheck::shouldFlipToImageRoots($config, true));
        $this->assertFalse(EnvironmentCheck::shouldFlipToImageRoots($config, false));
    }

    // ------------------------------------------------------------------
    //  The recovery flag
    // ------------------------------------------------------------------

    public function testPlantRecoveryFlagInContentDirWhenLocated()
    {
        $contentDir = rtrim(sys_get_temp_dir(), '/') . '/we-flag-' . uniqid();
        mkdir($contentDir . '/webp-express', 0777, true);

        try {
            TestableWodConfigLoader::plantRecoveryFlagForTest($contentDir . '/webp-express');

            $flagFile = $contentDir . '/webp-express/flags/to-wordpress/platform-change.flag';
            $this->assertFileExists($flagFile);
            $this->assertSame('', file_get_contents($flagFile));
        } finally {
            @unlink($contentDir . '/webp-express/flags/to-wordpress/platform-change.flag');
            @rmdir($contentDir . '/webp-express/flags/to-wordpress');
            @rmdir($contentDir . '/webp-express/flags');
            @rmdir($contentDir . '/webp-express');
            @rmdir($contentDir);
        }
    }

    public function testPlantRecoveryFlagByInspectionWhenContentDirNotLocated()
    {
        // e.g. the document root became unavailable: the failure happened
        // before the WebP Express content dir was located. The flag then
        // lands in the content dir found by inspection from the plugin dir.
        $base = rtrim(sys_get_temp_dir(), '/') . '/we-flag-' . uniqid();
        $wpContent = $base . '/wp-content';
        $pluginDir = $wpContent . '/plugins/webp-express';
        mkdir($wpContent . '/webp-express', 0777, true);
        mkdir($pluginDir, 0777, true);

        try {
            // null = pretend the content dir was NOT located (see the helper)
            TestableWodConfigLoader::plantRecoveryFlagForTest(null, $pluginDir);

            $this->assertFileExists($wpContent . '/webp-express/flags/to-wordpress/platform-change.flag');
            $this->assertFileDoesNotExist($wpContent . '/platform-change.flag');
        } finally {
            @unlink($wpContent . '/webp-express/flags/to-wordpress/platform-change.flag');
            @rmdir($wpContent . '/webp-express/flags/to-wordpress');
            @rmdir($wpContent . '/webp-express/flags');
            @rmdir($wpContent . '/webp-express');
            @rmdir($pluginDir);
            @rmdir($wpContent . '/plugins');
            @rmdir($wpContent);
            @rmdir($base);
        }
    }

    public function testPlantRecoveryFlagAbandonsWhenContentDirCannotBeSafelyEstablished()
    {
        // The plugin dir can be configured to live outside wp-content. When
        // no "webp-express" folder is verifiably there, nothing must be
        // written anywhere (#659).
        $base = rtrim(sys_get_temp_dir(), '/') . '/we-flag-' . uniqid();
        $pluginDir = $base . '/plugins/webp-express';
        mkdir($pluginDir, 0777, true);

        try {
            TestableWodConfigLoader::plantRecoveryFlagForTest(null, $pluginDir);

            $this->assertFileDoesNotExist($base . '/platform-change.flag');
            $this->assertFileDoesNotExist($base . '/webp-express/flags/to-wordpress/platform-change.flag');
        } finally {
            @rmdir($pluginDir);
            @rmdir($base . '/plugins');
            @rmdir($base);
        }
    }

    public function testPlantRecoveryFlagDoesNotOverwriteExistingFlag()
    {
        // Only written when missing - failing request storms must not
        // cause write storms (#659)
        $contentDir = rtrim(sys_get_temp_dir(), '/') . '/we-flag-' . uniqid();
        mkdir($contentDir . '/webp-express/flags/to-wordpress', 0777, true);
        file_put_contents($contentDir . '/webp-express/flags/to-wordpress/platform-change.flag', '12345');

        try {
            TestableWodConfigLoader::plantRecoveryFlagForTest($contentDir . '/webp-express');
            TestableWodConfigLoader::plantRecoveryFlagForTest($contentDir . '/webp-express');

            $this->assertSame('12345', file_get_contents($contentDir . '/webp-express/flags/to-wordpress/platform-change.flag'));
        } finally {
            @unlink($contentDir . '/webp-express/flags/to-wordpress/platform-change.flag');
            @rmdir($contentDir . '/webp-express/flags/to-wordpress');
            @rmdir($contentDir . '/webp-express/flags');
            @rmdir($contentDir . '/webp-express');
            @rmdir($contentDir);
        }
    }
}

class TestableWodConfigLoader extends \WebPExpress\WodConfigLoader
{
    public static function plantRecoveryFlagForTest($contentDirOverride = null, $pluginDirOverride = null)
    {
        parent::plantRecoveryFlag($contentDirOverride, $pluginDirOverride);
    }
}
