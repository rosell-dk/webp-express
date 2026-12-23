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
        unset($old['paths-used-in-htaccess']['image-roots']);

        $this->assertFalse(HTAccessRules::arePathsUsedInHTAccessOutdated2($old, $this->freshSet()));
    }

    public function testOutdatedWhenNoPathsUsedInHtaccessAtAll()
    {
        $this->assertTrue(HTAccessRules::arePathsUsedInHTAccessOutdated2(['operation-mode' => 'cdn-friendly'], $this->freshSet()));
    }
}
