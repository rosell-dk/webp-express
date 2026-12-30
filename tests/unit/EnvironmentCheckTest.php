<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\EnvironmentCheck;

/**
 * The #659 drift comparison - the pure part of it.
 *
 * These tests run against plain arrays (no WordPress, no filesystem), because
 * the comparison itself is deliberately pure: the WordPress-side gathering
 * (fresh image roots, doc-root flags) lives in thin methods around it.
 */
class EnvironmentCheckTest extends TestCase
{
    private function currentSnapshot()
    {
        return [
            'doc-root-available' => true,
            'doc-root-resolvable' => true,
            'doc-root-usable-for-structuring' => true,
            'image-roots' => [
                ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
                ['id' => 'themes', 'rel-path' => 'wp-content/themes', 'url' => 'http://example.com/wp-content/themes'],
            ],
            'document-root' => '/var/www/site',
        ];
    }

    public function testNoDriftWhenSnapshotsAreIdentical()
    {
        $result = EnvironmentCheck::compareSnapshots($this->currentSnapshot(), $this->currentSnapshot());

        $this->assertFalse($result['drift']);
        $this->assertSame([], $result['changes']);
    }

    public function testDetectsDocumentRootChange()
    {
        $stored = $this->currentSnapshot();
        $current = $this->currentSnapshot();
        $current['document-root'] = '/new/location';

        $result = EnvironmentCheck::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertContains('the document root has changed (was the site moved?)', $result['changes']);
    }

    /**
     * The structure-aware property: when a whole site moves and the document
     * root follows it, the rel-path based image-root definitions are
     * unchanged (they re-join with the current document root at request time).
     * The move must therefore be reported through the document-root entry
     * alone - not as a false image-roots change.
     */
    public function testUniformMoveOnlyReportsDocumentRoot()
    {
        $stored = $this->currentSnapshot();
        $current = $this->currentSnapshot();
        $current['document-root'] = '/moved/to/elsewhere';

        $result = EnvironmentCheck::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertSame(['the document root has changed (was the site moved?)'], $result['changes']);
    }

    public function testDetectsRelPathChange()
    {
        // e.g. wp-content was renamed or the uploads dir was relocated
        // relative to the document root
        $stored = $this->currentSnapshot();
        $current = $this->currentSnapshot();
        $current['image-roots'][0]['rel-path'] = 'wp-content/uploads-moved';

        $result = EnvironmentCheck::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertContains('the location of the uploads images folder has changed', $result['changes']);
    }

    public function testDetectsAbsPathOnlyDefChange()
    {
        // The #335 fallback stores abs-path definitions; a site move shows
        // up right there.
        $stored = $this->currentSnapshot();
        $stored['image-roots'][0] = ['id' => 'uploads', 'abs-path' => '/disk/the-content/uploads', 'url' => 'x'];
        $current = $this->currentSnapshot();
        $current['image-roots'][0] = ['id' => 'uploads', 'abs-path' => '/moved/the-content/uploads', 'url' => 'x'];

        $result = EnvironmentCheck::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertContains('the location of the uploads images folder has changed', $result['changes']);
    }

    public function testDetectsDocRootFlagChange()
    {
        // e.g. open_basedir was introduced, so the document root can no
        // longer be resolved. The three flags collapse into one phrase.
        $stored = $this->currentSnapshot();
        $current = $this->currentSnapshot();
        $current['doc-root-resolvable'] = false;
        $current['doc-root-usable-for-structuring'] = false;

        $result = EnvironmentCheck::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertContains('the document root is no longer usable', $result['changes']);
    }

    /**
     * The curation property: when the document root availability flips, the
     * image-root definitions change their storage form (rel-path becomes
     * abs-path) - but the actual locations are unchanged. That is a
     * consequence of the root cause, not nine separate changes: the
     * definitions must not be reported.
     */
    public function testStorageFormFlipWithSameLocationIsNotReportedPerRoot()
    {
        $stored = $this->currentSnapshot();
        $current = $this->currentSnapshot();

        // the doc root stopped being usable, so the current defs are stored
        // as abs-path instead of rel-path - same locations
        $current['doc-root-available'] = false;
        $current['doc-root-resolvable'] = false;
        $current['doc-root-usable-for-structuring'] = false;
        $current['image-roots'] = [
            ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'],
            ['id' => 'themes', 'abs-path' => '/var/www/site/wp-content/themes', 'url' => 'x'],
        ];

        $result = EnvironmentCheck::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertSame(['the document root is no longer usable'], $result['changes']);
    }

    public function testStorageFormFlipWithMovedLocationIsReported()
    {
        $stored = $this->currentSnapshot();
        $current = $this->currentSnapshot();
        $current['doc-root-available'] = false;
        $current['doc-root-resolvable'] = false;
        $current['doc-root-usable-for-structuring'] = false;
        // the site moved as well - the abs-path now points elsewhere
        $current['image-roots'] = [
            ['id' => 'uploads', 'abs-path' => '/moved/site/wp-content/uploads', 'url' => 'x'],
            ['id' => 'themes', 'abs-path' => '/moved/site/wp-content/themes', 'url' => 'x'],
        ];

        $result = EnvironmentCheck::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertContains('the location of the uploads images folder has changed', $result['changes']);
        $this->assertContains('the location of the themes images folder has changed', $result['changes']);
    }

    public function testDetectsRootMissingInStoredDef()
    {
        $stored = $this->currentSnapshot();
        unset($stored['image-roots'][1]);
        $stored['image-roots'] = array_values($stored['image-roots']);

        $result = EnvironmentCheck::compareSnapshots($stored, $this->currentSnapshot());

        $this->assertTrue($result['drift']);
        $this->assertContains('the location of the themes images folder has changed', $result['changes']);
    }

    public function testGetStoredSnapshotReadsLegacyDocumentRootPlacement()
    {
        // #665: configs saved before the #659 work may carry the
        // document-root at the config top level instead of inside the group
        $config = [
            'environment-when-config-was-saved' => [
                'doc-root-available' => true,
                'doc-root-resolvable' => true,
                'doc-root-usable-for-structuring' => true,
                'image-roots' => [],
                'document-root' => null,
            ],
            'document-root' => '/var/www/site',
        ];

        $stored = EnvironmentCheck::getStoredSnapshot($config);

        $this->assertSame('/var/www/site', $stored['document-root']);
    }

    public function testGetStoredSnapshotPrefersTheGroupPlacement()
    {
        $config = [
            'environment-when-config-was-saved' => [
                'document-root' => '/group/placement',
            ],
            'document-root' => '/legacy/placement',
        ];

        $stored = EnvironmentCheck::getStoredSnapshot($config);

        $this->assertSame('/group/placement', $stored['document-root']);
    }

    public function testGetStoredSnapshotReturnsFalseWhenMissing()
    {
        $this->assertFalse(EnvironmentCheck::getStoredSnapshot(['operation-mode' => 'cdn-friendly']));
    }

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
    //  The recovery cooldown (warm-server loop guard, #690 follow-up)
    // ------------------------------------------------------------------

    public function testRecoveryCoolsDownAfterRecentFailure()
    {
        $now = 1000000;
        $event = ['time' => $now - 60, 'recovered' => false];

        $this->assertTrue(EnvironmentCheck::isRecoveryCoolingDown($event, $now));
    }

    public function testRecoveryNotCoolingDownAfterOldFailure()
    {
        $now = 1000000;
        $event = ['time' => $now - 3601, 'recovered' => false];

        $this->assertFalse(EnvironmentCheck::isRecoveryCoolingDown($event, $now));
    }

    public function testRecoveryNotCoolingDownAfterSuccess()
    {
        $now = 1000000;
        $event = ['time' => $now - 60, 'recovered' => true];

        $this->assertFalse(EnvironmentCheck::isRecoveryCoolingDown($event, $now));
    }

    public function testRecoveryNotCoolingDownWithoutEvent()
    {
        $now = 1000000;

        $this->assertFalse(EnvironmentCheck::isRecoveryCoolingDown(false, $now));
        $this->assertFalse(EnvironmentCheck::isRecoveryCoolingDown([], $now));
        $this->assertFalse(EnvironmentCheck::isRecoveryCoolingDown(['recovered' => false], $now));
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
