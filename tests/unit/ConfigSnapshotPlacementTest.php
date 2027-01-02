<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\Config;
use WebPExpress\Migrations\ConfigToDatabaseMigrator;

require_once __DIR__ . '/../../lib/migrate/ConfigToDatabaseMigrator.php';

/**
 * #665: the save-time snapshot entries in config.json -
 * "document-root" and "paths-used-in-htaccess" - belong inside the
 * "environment-when-config-was-saved" group. The config-to-database
 * migration moves the legacy top-level values there in memory
 * (preserving the save-time values, so drift detection keeps working
 * across the update), and the readers tolerate both placements until
 * every config has been moved.
 *
 * Both helpers are pure array transforms, so these tests need no WordPress.
 */
class ConfigSnapshotPlacementTest extends TestCase
{
    private function storedPaths()
    {
        return [
            'wod-url-path' => 'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            'image-roots' => [
                ['id' => 'uploads', 'rel-path' => 'wp-content/uploads'],
            ],
        ];
    }

    // ------------------------------------------------------------------
    //  getStoredPathsUsedInHtaccess() - the tolerant reader
    // ------------------------------------------------------------------

    public function testGetterReadsTheGroupPlacement()
    {
        $config = [
            'environment-when-config-was-saved' => [
                'paths-used-in-htaccess' => $this->storedPaths(),
            ],
        ];

        $this->assertSame($this->storedPaths(), Config::getStoredPathsUsedInHtaccess($config));
    }

    public function testGetterReadsTheLegacyTopLevelPlacement()
    {
        $config = [
            'paths-used-in-htaccess' => $this->storedPaths(),
        ];

        $this->assertSame($this->storedPaths(), Config::getStoredPathsUsedInHtaccess($config));
    }

    public function testGetterPrefersTheGroupPlacement()
    {
        $groupPaths = $this->storedPaths();
        $groupPaths['wod-url-path'] = 'new-placement/wod.php';
        $config = [
            'environment-when-config-was-saved' => [
                'paths-used-in-htaccess' => $groupPaths,
            ],
            'paths-used-in-htaccess' => $this->storedPaths(),
        ];

        $this->assertSame($groupPaths, Config::getStoredPathsUsedInHtaccess($config));
    }

    public function testGetterReturnsFalseWhenNeitherPlacementExists()
    {
        $this->assertFalse(Config::getStoredPathsUsedInHtaccess(['operation-mode' => 'cdn-friendly']));
        $this->assertFalse(Config::getStoredPathsUsedInHtaccess(false));
    }

    // ------------------------------------------------------------------
    //  moveLegacySnapshotKeysToEnvironmentGroup() - ConfigToDatabaseMigrator (#683)
    // ------------------------------------------------------------------

    public function testMoveRelocatesBothLegacyKeysIntoTheGroup()
    {
        $config = [
            'operation-mode' => 'cdn-friendly',
            'environment-when-config-was-saved' => [
                'doc-root-available' => true,
                'image-roots' => [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
            ],
            'document-root' => '/var/www/site',
            'paths-used-in-htaccess' => $this->storedPaths(),
        ];

        $moved = ConfigToDatabaseMigrator::moveLegacySnapshotKeysToEnvironmentGroup($config);

        $this->assertArrayNotHasKey('document-root', $moved);
        $this->assertArrayNotHasKey('paths-used-in-htaccess', $moved);
        $group = $moved['environment-when-config-was-saved'];
        $this->assertSame('/var/www/site', $group['document-root']);
        $this->assertSame(
            'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            $group['wod-url-path']
        );
        // image-roots already lives in the environment group
        $this->assertSame([['id' => 'uploads', 'rel-path' => 'wp-content/uploads']], $group['image-roots']);
        $this->assertArrayNotHasKey('paths-used-in-htaccess', $group);
        // The rest of the group (and config) is untouched - the values are
        // moved, not re-stamped, so drift detection still compares against
        // the actual last-save environment.
        $this->assertTrue($group['doc-root-available']);
        $this->assertSame('cdn-friendly', $moved['operation-mode']);
    }

    public function testMoveFillsANullDocumentRootFromTheLegacyPlacement()
    {
        // Mirrors EnvironmentSnapshot::getStoredSnapshot(): a null group entry
        // (document root unavailable at save time in the group shape) does
        // not shadow a real legacy top-level value.
        $config = [
            'environment-when-config-was-saved' => ['document-root' => null],
            'document-root' => '/var/www/site',
        ];

        $moved = ConfigToDatabaseMigrator::moveLegacySnapshotKeysToEnvironmentGroup($config);

        $this->assertSame('/var/www/site', $moved['environment-when-config-was-saved']['document-root']);
        $this->assertArrayNotHasKey('document-root', $moved);
    }

    public function testMoveKeepsTheGroupValuesWhenBothPlacementsExist()
    {
        $config = [
            'environment-when-config-was-saved' => [
                'document-root' => '/group/placement',
                'paths-used-in-htaccess' => $this->storedPaths(),
            ],
            'document-root' => '/legacy/placement',
            'paths-used-in-htaccess' => ['wod-url-path' => 'legacy/wod.php'],
        ];

        $moved = ConfigToDatabaseMigrator::moveLegacySnapshotKeysToEnvironmentGroup($config);

        $this->assertArrayNotHasKey('document-root', $moved);
        $this->assertArrayNotHasKey('paths-used-in-htaccess', $moved);
        $group = $moved['environment-when-config-was-saved'];
        $this->assertSame('/group/placement', $group['document-root']);
        $this->assertSame(
            'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            $group['wod-url-path']
        );
        $this->assertSame([['id' => 'uploads', 'rel-path' => 'wp-content/uploads']], $group['image-roots']);
        $this->assertArrayNotHasKey('paths-used-in-htaccess', $group);
    }

    public function testMoveCreatesTheGroupWhenItIsMissingEntirely()
    {
        $config = [
            'document-root' => '/var/www/site',
            'paths-used-in-htaccess' => $this->storedPaths(),
        ];

        $moved = ConfigToDatabaseMigrator::moveLegacySnapshotKeysToEnvironmentGroup($config);

        $group = $moved['environment-when-config-was-saved'];
        $this->assertSame('/var/www/site', $group['document-root']);
        $this->assertSame(
            'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            $group['wod-url-path']
        );
        $this->assertSame([['id' => 'uploads', 'rel-path' => 'wp-content/uploads']], $group['image-roots']);
        $this->assertArrayNotHasKey('paths-used-in-htaccess', $group);
    }

    public function testMoveFlattensLegacyPathsInsideTheGroup()
    {
        $config = [
            'operation-mode' => 'cdn-friendly',
            'environment-when-config-was-saved' => [
                'doc-root-available' => true,
                'paths-used-in-htaccess' => $this->storedPaths(),
            ],
        ];

        $moved = ConfigToDatabaseMigrator::moveLegacySnapshotKeysToEnvironmentGroup($config);

        $group = $moved['environment-when-config-was-saved'];
        $this->assertArrayNotHasKey('paths-used-in-htaccess', $group);
        $this->assertSame(
            'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            $group['wod-url-path']
        );
        $this->assertSame([['id' => 'uploads', 'rel-path' => 'wp-content/uploads']], $group['image-roots']);
        $this->assertTrue($group['doc-root-available']);
    }

    public function testMoveIsANoOpWhenAlreadyInTheNewPlacement()
    {
        $config = [
            'operation-mode' => 'cdn-friendly',
            'environment-when-config-was-saved' => [
                'document-root' => '/var/www/site',
                'image-roots' => [['id' => 'uploads', 'rel-path' => 'wp-content/uploads']],
                'wod-url-path' => 'wp-content/plugins/webp-express/wod/webp-on-demand.php',
            ],
        ];

        $this->assertEquals($config, ConfigToDatabaseMigrator::moveLegacySnapshotKeysToEnvironmentGroup($config));
    }

    public function testMoveIsANoOpWhenThereIsNothingToMove()
    {
        $config = ['operation-mode' => 'cdn-friendly'];

        $this->assertEquals($config, ConfigToDatabaseMigrator::moveLegacySnapshotKeysToEnvironmentGroup($config));
    }
}
