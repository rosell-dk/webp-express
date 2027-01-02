<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;

/**
 * Guards against the outdated EWWW pricing claim creeping back (#661).
 *
 * The plugin description and UI used to say that all you ever had to pay
 * was a "one dollar start-up fee" and that EWWW did not charge credits for
 * WebP conversions. EWWW changed its pricing (reported in #557), so the
 * shipped text must link to the plans page without stating a price or a
 * credits model that may go stale again.
 *
 * Scope: the user-facing files that carried the claim. Vendored code under
 * vendor/ is deliberately excluded — it is fixed upstream. In README.txt,
 * the Changelog section is excluded as well: it legitimately mentions the
 * old claim when recording its removal.
 *
 * @coversNothing
 */
class EwwwPricingTextTest extends TestCase
{
    /**
     * @dataProvider shippedFilesProvider
     */
    public function testOutdatedEwwwPricingClaimIsGone($relativePath)
    {
        $baseDir = str_replace('\\', '/', dirname(__DIR__, 2));
        $content = file_get_contents($baseDir . '/' . $relativePath);

        $this->assertNotFalse($content, 'Could not read ' . $relativePath);

        // The README.txt changelog mentions the old claim historically.
        $changelogPos = strpos($content, '== Changelog ==');
        if ($changelogPos !== false) {
            $content = substr($content, 0, $changelogPos);
        }

        $this->assertStringNotContainsStringIgnoringCase('one dollar', $content);
        $this->assertStringNotContainsStringIgnoringCase('1 USD startup', $content);
        $this->assertStringNotContainsStringIgnoringCase(
            'do not charge credits for webp conversions',
            $content
        );
        $this->assertStringContainsString('ewww.io/plans', $content);
    }

    public function shippedFilesProvider()
    {
        return [
            'WordPress.org readme' => ['README.txt'],
            'GitHub readme' => ['README.md'],
            'welcome screen' => ['lib/options/page-welcome.php'],
            'ewww converter options' => ['lib/options/options/conversion-options/converter-options/ewww.php'],
        ];
    }
}
