<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\EnvironmentSnapshot;

/**
 * The #659 drift comparison - the pure part of it.
 *
 * These tests run against plain arrays (no WordPress, no filesystem), because
 * the comparison itself is deliberately pure: the WordPress-side gathering
 * (fresh image roots, doc-root flags) lives in thin methods around it.
 */
class EnvironmentSnapshotTest extends TestCase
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
        $result = EnvironmentSnapshot::compareSnapshots($this->currentSnapshot(), $this->currentSnapshot());

        $this->assertFalse($result['drift']);
        $this->assertSame([], $result['changes']);
    }

    public function testDetectsDocumentRootChange()
    {
        $stored = $this->currentSnapshot();
        $current = $this->currentSnapshot();
        $current['document-root'] = '/new/location';

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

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

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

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

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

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

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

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

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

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

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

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

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertContains('the location of the uploads images folder has changed', $result['changes']);
        $this->assertContains('the location of the themes images folder has changed', $result['changes']);
    }

    public function testDetectsRootMissingInStoredDef()
    {
        $stored = $this->currentSnapshot();
        unset($stored['image-roots'][1]);
        $stored['image-roots'] = array_values($stored['image-roots']);

        $result = EnvironmentSnapshot::compareSnapshots($stored, $this->currentSnapshot());

        $this->assertTrue($result['drift']);
        $this->assertContains('the location of the themes images folder has changed', $result['changes']);
    }

    public function testDetectsRootMissingInCurrentDef()
    {
        $current = $this->currentSnapshot();
        unset($current['image-roots'][1]);
        $current['image-roots'] = array_values($current['image-roots']);

        $result = EnvironmentSnapshot::compareSnapshots($this->currentSnapshot(), $current);

        $this->assertTrue($result['drift']);
        $this->assertContains('the location of the themes images folder has changed', $result['changes']);
    }

    /**
     * New-format definitions carry both abs-path and rel-path (#696). On a
     * uniform site move the abs-paths change too, but the rel-paths stay the
     * same - only the document root change is reported, not false per-root
     * changes.
     */
    public function testNewFormatUniformMoveOnlyReportsDocumentRoot()
    {
        $stored = $this->newFormatSnapshot('/old/site');
        $current = $this->newFormatSnapshot('/moved/site');

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertSame(['the document root has changed (was the site moved?)'], $result['changes']);
    }

    public function testNewFormatFormFlipWithSameLocationIsNotReportedPerRoot()
    {
        $stored = $this->newFormatSnapshot('/var/www/site');
        $current = $stored;
        $current['doc-root-available'] = false;
        $current['doc-root-resolvable'] = false;
        $current['doc-root-usable-for-structuring'] = false;
        $current['document-root'] = null;
        // Generation with no document root emits abs-path only.
        $current['image-roots'] = [
            ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'],
            ['id' => 'themes', 'abs-path' => '/var/www/site/wp-content/themes', 'url' => 'x'],
        ];

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertSame(['the document root is no longer usable'], $result['changes']);
    }

    public function testUpgradingLegacyRelOnlyDefsToNewSchemaIsNotADrift()
    {
        $stored = $this->currentSnapshot(); // legacy rel-path-only fixtures
        $current = $this->newFormatSnapshot('/var/www/site');

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

        $this->assertFalse($result['drift']);
        $this->assertSame([], $result['changes']);
    }

    /**
     * The document root was reconfigured to somewhere else without moving the
     * site: the fresh definitions fall back to the same abs-paths, so only the
     * document root change is reported as the root cause.
     */
    public function testDocumentRootChangedWithoutSiteMoveOnlyReportsDocumentRoot()
    {
        $stored = $this->newFormatSnapshot('/var/www/site');
        $current = $stored;
        $current['document-root'] = '/somewhere/else';
        $current['image-roots'] = [
            ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'],
            ['id' => 'themes', 'abs-path' => '/var/www/site/wp-content/themes', 'url' => 'x'],
        ];

        $result = EnvironmentSnapshot::compareSnapshots($stored, $current);

        $this->assertTrue($result['drift']);
        $this->assertSame(['the document root has changed (was the site moved?)'], $result['changes']);
    }

    private function newFormatSnapshot($documentRoot)
    {
        return [
            'doc-root-available' => true,
            'doc-root-resolvable' => true,
            'doc-root-usable-for-structuring' => true,
            'image-roots' => [
                [
                    'id' => 'uploads',
                    'abs-path' => $documentRoot . '/wp-content/uploads',
                    'rel-path' => 'wp-content/uploads',
                    'url' => 'x',
                ],
                [
                    'id' => 'themes',
                    'abs-path' => $documentRoot . '/wp-content/themes',
                    'rel-path' => 'wp-content/themes',
                    'url' => 'x',
                ],
            ],
            'document-root' => $documentRoot,
        ];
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

        $stored = EnvironmentSnapshot::getStoredSnapshot($config);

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

        $stored = EnvironmentSnapshot::getStoredSnapshot($config);

        $this->assertSame('/group/placement', $stored['document-root']);
    }

    public function testGetStoredSnapshotReturnsFalseWhenMissing()
    {
        $this->assertFalse(EnvironmentSnapshot::getStoredSnapshot(['operation-mode' => 'cdn-friendly']));
    }
}
