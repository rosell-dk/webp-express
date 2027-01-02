<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\ImageRoot;
use WebPExpress\ImageRoots;

/**
 * The unambiguous image-root definition schema (#696):
 *
 * - every generated definition carries "abs-path";
 * - "rel-path" is optional and emitted per root when computable;
 * - one resolver (ImageRoot) owns the preference/fallback rule;
 * - drift detection and the outdated-rules check share one location
 *   comparison;
 * - legacy either/or definitions remain readable.
 */
class ImageRootSchemaTest extends TestCase
{
    private $previousDocumentRoot;

    protected function setUp(): void
    {
        $this->previousDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : null;
    }

    protected function tearDown(): void
    {
        if ($this->previousDocumentRoot === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        }
    }

    // ------------------------------------------------------------------
    //  Resolver: preference/fallback rule
    // ------------------------------------------------------------------

    public function testNewDefinitionPrefersRelPathWhenDocumentRootIsAvailable()
    {
        $_SERVER['DOCUMENT_ROOT'] = '/var/www/site';
        $root = new ImageRoot([
            'id' => 'uploads',
            'abs-path' => '/old/disk/uploads',
            'rel-path' => 'wp-content/uploads',
            'url' => 'http://example.com/wp-content/uploads',
        ]);

        $this->assertSame('/var/www/site/wp-content/uploads', $root->getAbsPath());
    }

    /**
     * The main reason abs-path is stored alongside rel-path: losing the
     * document root no longer throws for a definition that was generated
     * with a rel-path, it falls back to the stored absolute path.
     */
    public function testNewDefinitionFallsBackToAbsPathWhenDocumentRootIsUnavailable()
    {
        unset($_SERVER['DOCUMENT_ROOT']);
        $root = new ImageRoot([
            'id' => 'uploads',
            'abs-path' => '/srv/disk/uploads',
            'rel-path' => 'wp-content/uploads',
            'url' => 'http://example.com/wp-content/uploads',
        ]);

        $this->assertSame('/srv/disk/uploads', $root->getAbsPath());
    }

    public function testAbsPathOnlyDefinitionStillWorksWhenDocumentRootIsAvailable()
    {
        $_SERVER['DOCUMENT_ROOT'] = '/var/www/site';
        $root = new ImageRoot([
            'id' => 'uploads',
            'abs-path' => '/srv/disk/uploads',
            'url' => 'http://example.com/wp-content/uploads',
        ]);

        $this->assertSame('/srv/disk/uploads', $root->getAbsPath());
    }

    public function testLegacyRelOnlyDefinitionStillThrowsWhenDocumentRootIsUnavailable()
    {
        unset($_SERVER['DOCUMENT_ROOT']);
        $root = new ImageRoot([
            'id' => 'uploads',
            'rel-path' => 'wp-content/uploads',
            'url' => 'http://example.com/wp-content/uploads',
        ]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('DOCUMENT_ROOT is unavailable');
        $root->getAbsPath();
    }

    public function testDefinitionWithoutAnyPathThrows()
    {
        $_SERVER['DOCUMENT_ROOT'] = '/var/www/site';
        $root = new ImageRoot([
            'id' => 'uploads',
            'url' => 'http://example.com/wp-content/uploads',
        ]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('must either have a "rel-path" or "abs-path"');
        $root->getAbsPath();
    }

    /**
     * The resolver joins rel-path with the document root without doubling the
     * separator when DOCUMENT_ROOT ends in a backslash (Windows, #557).
     */
    public function testWindowsBackslashTrailingDocumentRootDoesNotDoubleSeparator()
    {
        $_SERVER['DOCUMENT_ROOT'] = 'C:\\sites\\site\\';
        $root = new ImageRoot([
            'id' => 'uploads',
            'abs-path' => 'C:\\sites\\site\\wp-content\\uploads',
            'rel-path' => 'wp-content/uploads',
            'url' => 'http://example.com/wp-content/uploads',
        ]);

        $this->assertSame('C:\\sites\\site/wp-content/uploads', $root->getAbsPath());
    }

    // ------------------------------------------------------------------
    //  Shared location comparison
    // ------------------------------------------------------------------

    private function newFormatDef($id, $abs, $rel)
    {
        $def = ['id' => $id, 'abs-path' => $abs];
        if ($rel !== null) {
            $def['rel-path'] = $rel;
        }
        return $def;
    }

    public function testUniformSiteMoveWithBothPathsIsSameLocation()
    {
        $stored = $this->newFormatDef('uploads', '/old/site/wp-content/uploads', 'wp-content/uploads');
        $current = $this->newFormatDef('uploads', '/new/site/wp-content/uploads', 'wp-content/uploads');

        $this->assertFalse(ImageRoot::locationChanged(
            $stored,
            $current,
            '/old/site',
            '/new/site'
        ));
    }

    public function testRelPathChangeIsADifferentLocation()
    {
        $stored = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads');
        $current = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads-moved');

        $this->assertTrue(ImageRoot::locationChanged($stored, $current, '/var/www/site', '/var/www/site'));
    }

    public function testNewDefinitionToAbsOnlyFormFlipWithSameLocationIsNotAChange()
    {
        // The document root became unavailable, so generation emits abs-path
        // only at the same location.
        $stored = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads');
        $current = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', null);

        $this->assertFalse(ImageRoot::locationChanged($stored, $current, '/var/www/site', null));
    }

    public function testAbsOnlyToNewDefinitionFormFlipWithSameLocationIsNotAChange()
    {
        $stored = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', null);
        $current = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads');

        $this->assertFalse(ImageRoot::locationChanged($stored, $current, null, '/var/www/site'));
    }

    public function testLegacyRelOnlyToAbsOnlySameLocationIsNotAChange()
    {
        $stored = ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'x'];
        $current = ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'];

        $this->assertFalse(ImageRoot::locationChanged($stored, $current, '/var/www/site', '/var/www/site'));
    }

    public function testLegacyRelOnlyToAbsOnlyMovedLocationIsAChange()
    {
        $stored = ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'x'];
        $current = ['id' => 'uploads', 'abs-path' => '/moved/site/wp-content/uploads', 'url' => 'x'];

        $this->assertTrue(ImageRoot::locationChanged($stored, $current, '/var/www/site', '/var/www/site'));
    }

    public function testLegacyAbsOnlyToRelOnlySameLocationIsNotAChange()
    {
        $stored = ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'];
        $current = ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'x'];

        $this->assertFalse(ImageRoot::locationChanged($stored, $current, '/var/www/site', '/var/www/site'));
    }

    public function testMixedFormWithoutDocumentRootIsFailSafeChanged()
    {
        $stored = ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'x'];
        $current = ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'];

        $this->assertTrue(ImageRoot::locationChanged($stored, $current, null, null));
    }

    public function testWindowsSeparatorsAndTrailingSlashAreNormalizedForComparison()
    {
        $stored = ['id' => 'uploads', 'abs-path' => 'C:\\sites\\site\\wp-content\\uploads', 'url' => 'x'];
        $current = ['id' => 'uploads', 'abs-path' => 'C:/sites/site/wp-content/uploads/', 'url' => 'x'];

        $this->assertFalse(ImageRoot::locationChanged($stored, $current));
    }

    public function testDefinitionSetsCompareByLocationAndHandleSchemaUpgrade()
    {
        $stored = [
            ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'http://example.com/wp-content/uploads'],
            [
                'id' => 'themes',
                'abs-path' => '/var/www/site/wp-content/themes',
                'rel-path' => 'wp-content/themes',
                'url' => 'x',
            ],
        ];
        $current = [
            $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads'),
            $this->newFormatDef('themes', '/var/www/site/wp-content/themes', 'wp-content/themes'),
        ];

        $this->assertFalse(ImageRoot::definitionSetsHaveDifferentLocations(
            $stored,
            $current,
            '/var/www/site',
            '/var/www/site'
        ));

        $moved = $current;
        $moved[1]['rel-path'] = 'wp-content/themes-moved';
        $this->assertTrue(ImageRoot::definitionSetsHaveDifferentLocations(
            $stored,
            $moved,
            '/var/www/site',
            '/var/www/site'
        ));
    }

    public function testDefinitionSetsTreatMissingRootAsChanged()
    {
        $stored = [
            $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads'),
        ];
        $current = [
            $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads'),
            $this->newFormatDef('themes', '/var/www/site/wp-content/themes', 'wp-content/themes'),
        ];

        $this->assertTrue(ImageRoot::definitionSetsHaveDifferentLocations(
            $stored,
            $current,
            '/var/www/site',
            '/var/www/site'
        ));
    }

    public function testDefinitionSetsTreatRootRemovedFromCurrentAsChanged()
    {
        $stored = [
            $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads'),
            $this->newFormatDef('themes', '/var/www/site/wp-content/themes', 'wp-content/themes'),
        ];
        $current = [
            $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads'),
        ];

        $this->assertTrue(ImageRoot::definitionSetsHaveDifferentLocations(
            $stored,
            $current,
            '/var/www/site',
            '/var/www/site'
        ));
    }

    public function testRelPathComparisonIsNormalized()
    {
        $stored = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content\\uploads/');
        $current = $this->newFormatDef('uploads', '/var/www/site/wp-content/uploads', 'wp-content/uploads');

        $this->assertFalse(ImageRoot::locationChanged($stored, $current, '/var/www/site', '/var/www/site'));
    }

    public function testWindowsPathsCompareCaseInsensitively()
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows path case-insensitivity.');
        }
        $stored = ['id' => 'uploads', 'abs-path' => 'C:/Sites/Site/wp-content/uploads', 'url' => 'x'];
        $current = ['id' => 'uploads', 'abs-path' => 'c:/sites/site/wp-content/uploads', 'url' => 'x'];

        $this->assertFalse(ImageRoot::locationChanged($stored, $current));
    }

    // ------------------------------------------------------------------
    //  Rel-path retrieval for CacheMover
    // ------------------------------------------------------------------

    public function testGetRelPathFromDefUsesStoredRelPath()
    {
        $def = $this->newFormatDef('uploads', '/other/uploads', 'wp-content/uploads');

        $this->assertSame('wp-content/uploads', ImageRoot::getRelPathFromDef($def, '/var/www/site'));
    }

    public function testGetRelPathFromDefDerivesFromAbsPathAndDocumentRoot()
    {
        $def = ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'];

        $this->assertSame('wp-content/uploads', ImageRoot::getRelPathFromDef($def, '/var/www/site'));
    }

    public function testGetRelPathFromDefReturnsNullWhenCannotBeLocated()
    {
        $outside = ['id' => 'uploads', 'abs-path' => '/disk/uploads', 'url' => 'x'];
        $this->assertNull(ImageRoot::getRelPathFromDef($outside, '/var/www/site'));

        $noRoot = ['id' => 'uploads', 'abs-path' => '/var/www/site/wp-content/uploads', 'url' => 'x'];
        $this->assertNull(ImageRoot::getRelPathFromDef($noRoot, null));
    }

    /**
     * Old-format wod-options.json / stored foundations (rel-only or abs-only
     * definitions) remain readable until regeneration rewrites them.
     */
    public function testLegacyEitherOrDefinitionsInImageRootsStillResolve()
    {
        $_SERVER['DOCUMENT_ROOT'] = '/var/www/site';
        $roots = new ImageRoots([
            ['id' => 'uploads', 'rel-path' => 'wp-content/uploads', 'url' => 'x'],
            ['id' => 'themes', 'abs-path' => '/srv/themes', 'url' => 'y'],
        ]);

        $this->assertSame('/var/www/site/wp-content/uploads', $roots->byId('uploads')->getAbsPath());
        $this->assertSame('/srv/themes', $roots->byId('themes')->getAbsPath());
    }
}
