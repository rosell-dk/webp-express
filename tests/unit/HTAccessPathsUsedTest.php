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
 * Since migration 21 (todo 013, #665) the stored set lives inside the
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
        // The current placement (since migration 21, todo 013): inside the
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
     * top level (todo 013) - they must still compare correctly until the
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
}
