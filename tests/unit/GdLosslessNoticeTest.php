<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\Migrations\GdLosslessNotice;

require_once __DIR__ . '/../../lib/migrate/GdLosslessNotice.php';

class GdLosslessNoticeTest extends TestCase
{
    private function createConfig($imageTypes, $converters)
    {
        $normalized = [];
        foreach ($converters as $converter) {
            if (is_string($converter)) {
                $converter = ['converter' => $converter];
            }
            if (!isset($converter['options'])) {
                $converter['options'] = [];
            }
            $normalized[] = $converter;
        }
        return [
            'image-types' => $imageTypes,
            'converters' => $normalized,
        ];
    }

    public function testNoNoticeWhenGdIsNotInStack()
    {
        $config = $this->createConfig(1, ['cwebp']);
        $this->assertNull(GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testNoNoticeWhenGdCannotEncodeLossless()
    {
        $config = $this->createConfig(1, ['gd']);
        $this->assertNull(GdLosslessNotice::getNoticeVariant($config, false));
    }

    public function testGdOnlyNoticeWhenPngsDisabled()
    {
        $config = $this->createConfig(1, ['gd']);
        $this->assertSame('pngs-disabled-gd-only', GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testOthersNoticeWhenPngsDisabledAndAnotherLosslessConverterWorks()
    {
        $config = $this->createConfig(1, ['cwebp', 'gd']);
        $this->assertSame('pngs-disabled-others', GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testEwwwCountsAsLosslessCapable()
    {
        $config = $this->createConfig(1, ['ewww', 'gd']);
        $this->assertSame('pngs-disabled-others', GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testGdOnlyNoticeWhenOtherCapableConverterIsNotWorking()
    {
        $config = $this->createConfig(1, [
            ['converter' => 'cwebp', 'working' => false],
            'gd',
        ]);
        $this->assertSame('pngs-disabled-gd-only', GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testGdFirstNoticeWhenPngsEnabled()
    {
        $config = $this->createConfig(3, ['gd', 'cwebp']);
        $this->assertSame('gd-first', GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testPngOnlyStillGivesGdFirstNotice()
    {
        $config = $this->createConfig(2, ['gd']);
        $this->assertSame('gd-first', GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testNoNoticeWhenGdIsNotFirst()
    {
        $config = $this->createConfig(3, ['cwebp', 'gd']);
        $this->assertNull(GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testNoNoticeWhenGdIsDeactivated()
    {
        $config = $this->createConfig(3, [
            ['converter' => 'gd', 'deactivated' => true],
            'cwebp',
        ]);
        $this->assertNull(GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testNoNoticeWhenImageTypesIsNone()
    {
        $config = $this->createConfig(0, ['gd']);
        $this->assertNull(GdLosslessNotice::getNoticeVariant($config, true));
    }

    public function testLosslessCapableConverterIds()
    {
        $config = $this->createConfig(3, ['cwebp', 'gd', 'ewww']);

        $this->assertSame(
            ['cwebp', 'gd', 'ewww'],
            GdLosslessNotice::getLosslessCapableConverterIds($config, true)
        );
        $this->assertSame(
            ['cwebp', 'ewww'],
            GdLosslessNotice::getLosslessCapableConverterIds($config, false)
        );
    }

    public function testOtherLosslessCapableConverterIdsExcludesGd()
    {
        $config = $this->createConfig(3, ['cwebp', 'gd', 'ewww']);

        $this->assertSame(
            ['cwebp', 'ewww'],
            GdLosslessNotice::getOtherLosslessCapableConverterIds($config, true)
        );
    }

    public function testMessageTemplateExistsForMessageId()
    {
        $this->assertFileExists(
            __DIR__ . '/../../lib/dismissable-global-messages/' . GdLosslessNotice::MESSAGE_ID . '.php'
        );
    }
}
