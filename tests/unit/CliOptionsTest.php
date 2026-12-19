<?php

namespace WebPExpressTests;

require_once __DIR__ . '/../stubs/wp-cli.php';

use PHPUnit\Framework\TestCase;
use WebPExpress\CLI;

/**
 * Tests for the option parsing of `wp webp-express convert`.
 *
 * The parsing lives in CLI::getOverride(), which is private static and is
 * invoked through reflection. A stubbed WP_CLI (tests/stubs/wp-cli.php) makes
 * the class loadable without WP-CLI and turns WP_CLI::error() into an
 * exception we can assert on.
 *
 * @covers \WebPExpress\CLI
 */
class CliOptionsTest extends TestCase
{
    private static function getOverride($assocArgs)
    {
        $method = new \ReflectionMethod('WebPExpress\CLI', 'getOverride');
        $method->setAccessible(true);
        return $method->invoke(null, $assocArgs);
    }

    public function testNoOptionsGivesNoOverride()
    {
        $this->assertSame([], self::getOverride([]));
    }

    public function testQualityOverridesJpegAndPngQuality()
    {
        $this->assertSame(
            ['max-quality' => 55, 'png-quality' => 55],
            self::getOverride(['quality' => '55'])
        );
    }

    public function testNearLosslessOverridesJpegAndPngNearLossless()
    {
        $this->assertSame(
            ['png-near-lossless' => 40, 'jpeg-near-lossless' => 40],
            self::getOverride(['near-lossless' => '40'])
        );
    }

    public function testAlphaQualityIsMapped()
    {
        $this->assertSame(
            ['alpha-quality' => 70],
            self::getOverride(['alpha-quality' => '70'])
        );
    }

    // ---- auto-limit-headroom (#643) ----

    /**
     * @dataProvider validHeadroomProvider
     */
    public function testAutoLimitHeadroomIsMappedToJpegConfig($value, $expected)
    {
        $this->assertSame(
            ['jpeg-auto-limit-headroom' => $expected],
            self::getOverride(['auto-limit-headroom' => $value])
        );
    }

    public function validHeadroomProvider()
    {
        return [
            'lower bound' => ['0', 0],
            'default'     => ['30', 30],
            'upper bound' => ['100', 100],
        ];
    }

    /**
     * @dataProvider invalidHeadroomProvider
     */
    public function testInvalidAutoLimitHeadroomIsRejected($value)
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('auto-limit-headroom must be a number between 0 and 100');
        self::getOverride(['auto-limit-headroom' => $value]);
    }

    public function invalidHeadroomProvider()
    {
        return [
            'negative'      => ['-1'],
            'above 100'     => ['101'],
            'not a number'  => ['abc'],
            'empty'         => [''],
            'decimal'       => ['50.5'],
        ];
    }

    // ---- encoding ----

    /**
     * @dataProvider validEncodingProvider
     */
    public function testEncodingOverridesJpegAndPngEncoding($encoding)
    {
        $this->assertSame(
            ['png-encoding' => $encoding, 'jpeg-encoding' => $encoding],
            self::getOverride(['encoding' => $encoding])
        );
    }

    public function validEncodingProvider()
    {
        return [['auto'], ['lossy'], ['lossless']];
    }

    public function testInvalidEncodingIsRejected()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('encoding must be auto, lossy or lossless');
        self::getOverride(['encoding' => 'lossy-ish']);
    }

    // ---- converter ----

    public function testValidConverterIsAccepted()
    {
        $this->assertSame([], self::getOverride(['converter' => 'cwebp']));
    }

    public function testInvalidConverterIsRejected()
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"nope" is not a valid converter id.');
        self::getOverride(['converter' => 'nope']);
    }

    // ---- combinations ----

    public function testOptionsAreCombined()
    {
        $this->assertSame(
            [
                'max-quality' => 60,
                'png-quality' => 60,
                'jpeg-auto-limit-headroom' => 20,
                'png-encoding' => 'lossy',
                'jpeg-encoding' => 'lossy',
            ],
            self::getOverride([
                'quality' => '60',
                'auto-limit-headroom' => '20',
                'encoding' => 'lossy',
                'converter' => 'cwebp',
            ])
        );
    }
}
