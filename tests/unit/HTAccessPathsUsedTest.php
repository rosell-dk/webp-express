<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\HTAccessRules;

/**
 * The `paths-used-in-htaccess` comparison - what decides whether the
 * .htaccess rules are outdated (and must be regenerated on the next save).
 *
 * Since #659, the compared set includes the image-roots definition. The
 * method takes the fresh set as an optional argument, so these tests are
 * pure array comparisons without WordPress.
 *
 * Since migration 21 (#665) the stored set lives inside the
 * "environment-when-config-was-saved" group; configs saved before that
 * carry it at the config top level and are still read (tolerant reader).
 */
class HTAccessPathsUsedTest extends TestCase
{
    private function freshSet()
    {
        return [
            'wod-url-path' => 'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            'image-roots' => [
                ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
            ],
        ];
    }

    private function oldConfig()
    {
        // The current placement (since migration 21, #665): inside the
        // environment snapshot group.
        return [
            'environment-when-config-was-saved' => [
                'paths-used-in-htaccess' => [
                    'wod-url-path' => 'wp-content/plugins/webp-express/wod/webp-on-demand.php',
                    'image-roots' => [
                        ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
                    ],
                ],
            ],
        ];
    }

    private function legacyOldConfig()
    {
        // The pre-migration-21 placement: at the config top level.
        return [
            'paths-used-in-htaccess' => [
                'wod-url-path' => 'wp-content/plugins/webp-express/wod/webp-on-demand.php',
                'image-roots' => [
                    ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
                ],
            ],
        ];
    }

    public function testNotOutdatedWhenIdentical()
    {
        $this->assertFalse(HTAccessRules::arePathsUsedInHTAccessOutdated2($this->oldConfig(), $this->freshSet()));
    }

    public function testOutdatedWhenWodUrlPathChanged()
    {
        $old = $this->oldConfig();
        $fresh = $this->freshSet();
        $fresh['wod-url-path'] = 'wp-content-moved/plugins/webp-express/wod/webp-on-demand.php';

        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
    }

    public function testOutdatedWhenImageRootsChanged()
    {
        $old = $this->oldConfig();
        $fresh = $this->freshSet();
        $fresh['image-roots'][0]['rel-path'] = 'wp-content/uploads-moved';

        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
    }

    /**
     * A config saved before the image-roots entry existed cannot be compared
     * for it (the pre-introduction behaviour is unknowable), so it must not
     * trigger - the daily platform-change check covers those configs
     * through the environment snapshot instead (#659).
     */
    public function testNotOutdatedWhenImageRootsIsMissingInOldConfig()
    {
        $old = $this->oldConfig();
        unset($old['environment-when-config-was-saved']['paths-used-in-htaccess']['image-roots']);

        $this->assertFalse(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $this->freshSet()));
    }

    /**
     * Configs saved before migration 21 carry the stored set at the config
     * top level (#665) - they must still compare correctly until the
     * migration (or the next save) moves them.
     */
    public function testNotOutdatedWhenIdenticalInLegacyPlacement()
    {
        $this->assertFalse(HTAccessRules::arePathsUsedInHTAccessOutdated2($this->legacyOldConfig(), $this->freshSet()));
    }

    public function testOutdatedWhenChangedInLegacyPlacement()
    {
        $old = $this->legacyOldConfig();
        $fresh = $this->freshSet();
        $fresh['image-roots'][0]['rel-path'] = 'wp-content/uploads-moved';

        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
    }

    /**
     * When both placements are present (a config saved by a version that
     * writes the group but still carries a stale top-level entry), the
     * group placement is the authoritative one.
     */
    public function testGroupPlacementWinsOverLegacyPlacement()
    {
        $old = $this->legacyOldConfig();
        $old['environment-when-config-was-saved']['paths-used-in-htaccess'] = [
            'wod-url-path' => 'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            'image-roots' => [
                ['id' => 'uploads', 'rel-path' => 'wp-content/uploads-moved', 'url' => 'http://example.com/wp-content/uploads'],
            ],
        ];
        $fresh = $this->freshSet();
        $fresh['image-roots'][0]['rel-path'] = 'wp-content/uploads-moved';

        $this->assertFalse(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
    }

    public function testOutdatedWhenNoPathsUsedInHtaccessAtAll()
    {
        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2(['operation-mode' => 'cdn-friendly'], $this->freshSet()));
    }

    /**
     * A root present in the stored set but absent from the fresh set is a
     * change too (both directions are compared, #696 review).
     */
    public function testOutdatedWhenRootPresentInStoredButMissingInFresh()
    {
        $old = $this->oldConfig();
        $old['environment-when-config-was-saved']['paths-used-in-htaccess']['image-roots'][] =
            ['id' => 'themes', 'rel-path' => 'wp-content/themes', 'url' => 'http://example.com/wp-content/themes'];

        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $this->freshSet()));
        $this->assertSame(
            ['image-roots'],
            HTAccessRules::getChangedPathsUsedInHtaccess($old, $this->freshSet())
        );
    }

    /**
     * #696: an old rel-path-only stored set upgraded to the new schema
     * (abs-path added, same rel-path) is not a paths change.
     */
    public function testNotOutdatedWhenNewSchemaAddsAbsPathToSameRelPath()
    {
        $old = $this->oldConfig();
        $fresh = $this->freshSet();
        $fresh['image-roots'][0]['abs-path'] = '/var/www/site/wp-content/uploads';

        $this->assertFalse(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
        $this->assertSame([], HTAccessRules::getChangedPathsUsedInHtaccess($old, $fresh));
    }

    /**
     * #696: form flips are compared by location here too (same shared
     * semantics as EnvironmentSnapshot), so a stored rel-path and a fresh
     * abs-path resolving to the same location is not outdated.
     */
    public function testNotOutdatedForRelToAbsFormFlipWithSameLocation()
    {
        $old = $this->oldConfig();
        $old['environment-when-config-was-saved']['document-root'] = '/var/www/site';
        $fresh = $this->freshSet();
        $fresh['image-roots'] = [
            ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
        ];

        $this->assertFalse(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
    }

    public function testOutdatedForRelToAbsFormFlipWithMovedLocation()
    {
        $old = $this->oldConfig();
        $old['environment-when-config-was-saved']['document-root'] = '/var/www/site';
        $fresh = $this->freshSet();
        $fresh['image-roots'] = [
            ['id' => 'uploads', 'abs-path' => '/moved/site/wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
        ];

        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
        $this->assertSame(
            ['image-roots'],
            HTAccessRules::getChangedPathsUsedInHtaccess($old, $fresh)
        );
    }

    public function testOutdatedWhenBothFormsPresentAndRelPathChanged()
    {
        $old = $this->oldConfig();
        $old['environment-when-config-was-saved']['paths-used-in-htaccess']['image-roots'][0]['abs-path'] =
            '/var/www/site/wp-content/uploads';
        $fresh = $this->freshSet();
        $fresh['image-roots'][0]['abs-path'] = '/var/www/site/wp-content/uploads';
        $fresh['image-roots'][0]['rel-path'] = 'wp-content/uploads-moved';

        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $fresh));
    }

    /**
     * The outdated-rules warning in page-messages uses the same per-property
     * helper, so a form flip of the same location is not listed as changed
     * while an actual change is.
     */
    public function testChangedPathsHelperReportsOnlyActualChanges()
    {
        $old = $this->oldConfig();
        $fresh = $this->freshSet();
        $this->assertSame([], HTAccessRules::getChangedPathsUsedInHtaccess($old, $fresh));

        $fresh['image-roots'][0]['rel-path'] = 'wp-content/uploads-moved';
        $this->assertSame(
            ['image-roots'],
            HTAccessRules::getChangedPathsUsedInHtaccess($old, $fresh)
        );

        $fresh = $this->freshSet();
        $fresh['wod-url-path'] = 'moved/wod.php';
        $this->assertSame(
            ['wod-url-path'],
            HTAccessRules::getChangedPathsUsedInHtaccess($old, $fresh)
        );
    }
}
