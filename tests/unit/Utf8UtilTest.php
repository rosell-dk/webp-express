<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\Utf8Util;

/**
 * Tests for Utf8Util — the PHP 5.6-safe replacements for the deprecated
 * utf8_encode() and for extension-dependent UTF-8 validation (see #642).
 *
 * @covers \WebPExpress\Utf8Util
 */
class Utf8UtilTest extends TestCase
{
    // ---- isValidUtf8 ----

    /**
     * @dataProvider isValidUtf8Provider
     */
    public function testIsValidUtf8($input, $expected)
    {
        $this->assertSame($expected, Utf8Util::isValidUtf8($input));
    }

    public function isValidUtf8Provider()
    {
        return [
            'ascii'                        => ['image.jpg', true],
            'empty string'                 => ['', true],
            'NUL byte is valid ASCII'      => ["a\x00b", true],
            'all ASCII bytes'              => [implode('', array_map('chr', range(0, 127))), true],
            '2-byte sequence (é)'          => ["caf\xC3\xA9", true],
            '3-byte sequence (日)'         => ["\xE6\x97\xA5", true],
            '4-byte sequence (emoji)'      => ["\xF0\x9F\x98\x80", true],
            'mixed ascii and multibyte'    => ["a\xC3\xA9b\xE6\x97\xA5c\xF0\x9F\x98\x80", true],
            'lone latin1 byte (é)'         => ["caf\xE9", false],
            'windows-1252 smart quote'     => ["\x93quoted\x94", false],
            'truncated 2-byte sequence'    => ["\xC3", false],
            'truncated 4-byte sequence'    => ["\xF0\x9F\x98", false],
            'bad continuation byte'        => ["\xC3\x28", false],
            'lone continuation byte'       => ["\x80", false],
            'overlong encoding of /'       => ["\xC0\xAF", false],
            'overlong encoding of NUL'     => ["\xC0\x80", false],
            'UTF-16 surrogate (U+D800)'    => ["\xED\xA0\x80", false],
            'above U+10FFFF'               => ["\xF5\x80\x80\x80", false],
            'valid prefix, invalid suffix' => ["caf\xC3\xA9\xE9", false],
            'invalid byte mid-string'      => ["ok\xFFok", false],
        ];
    }

    // ---- utf8Encode ----

    /**
     * @dataProvider utf8EncodeProvider
     */
    public function testUtf8Encode($input, $expected)
    {
        $this->assertSame($expected, Utf8Util::utf8Encode($input));
    }

    public function utf8EncodeProvider()
    {
        return [
            'empty string'              => ['', ''],
            'ascii unchanged'           => ['image.jpg', 'image.jpg'],
            'NUL byte preserved'        => ["a\x00b", "a\x00b"],
            'all ASCII bytes unchanged' => [
                implode('', array_map('chr', range(0, 127))),
                implode('', array_map('chr', range(0, 127))),
            ],
            'latin1 é'                  => ["caf\xE9", "caf\xC3\xA9"],
            'single latin1 byte'        => ["\xE9", "\xC3\xA9"],
            'lowest two-byte mapping'   => ["\x80", "\xC2\x80"],
            'highest two-byte mapping'  => ["\xFF", "\xC3\xBF"],
            'latin1 ñ and ü'            => ["ma\xF1ana\x00\xFC", "ma\xC3\xB1ana\x00\xC3\xBC"],
            'mixed ascii and latin1'    => ["a\xE9b\xE8c", "a\xC3\xA9b\xC3\xA8c"],
        ];
    }

    /**
     * Byte-for-byte equivalence with the native utf8_encode() over the whole
     * input range 0x00-0xFF. mb_convert_encoding() from ISO-8859-1 is used as
     * the oracle (it is not deprecated); mbstring is a PHPUnit requirement,
     * but skip gracefully if it is ever absent.
     */
    public function testUtf8EncodeMatchesNativeBehaviorForAllBytes()
    {
        if (!function_exists('mb_convert_encoding')) {
            $this->markTestSkipped('mbstring is not available');
        }
        $allBytes = implode('', array_map('chr', range(0, 255)));
        $this->assertSame(
            mb_convert_encoding($allBytes, 'UTF-8', 'ISO-8859-1'),
            Utf8Util::utf8Encode($allBytes)
        );
    }

    /**
     * The output must always be valid UTF-8, so json_encode() no longer
     * returns false — the original problem utf8ize() was added to fix
     * (commit 4265096).
     */
    public function testUtf8EncodeOutputIsJsonEncodable()
    {
        $inputs = [
            "caf\xE9",
            "\x80\x93\x94\xFF",
            "path/to/\xE9l\xE8ve.jpg",
            implode('', array_map('chr', range(0, 255))),
        ];
        foreach ($inputs as $input) {
            $encoded = Utf8Util::utf8Encode($input);
            $this->assertTrue(Utf8Util::isValidUtf8($encoded));
            $this->assertNotFalse(json_encode(['path' => $encoded]));
        }
    }

    /**
     * utf8Encode() is a drop-in replacement for utf8_encode(), which means it
     * assumes the input is ISO-8859-1 and is NOT idempotent: feeding it a
     * string that is already UTF-8 double-encodes it. Callers must guard with
     * isValidUtf8() first. This test pins that legacy behaviour so the
     * replacement cannot silently change semantics.
     */
    public function testUtf8EncodeDoubleEncodesAlreadyUtf8InputLikeTheNativeFunction()
    {
        // "café" in UTF-8, re-encoded as if it were ISO-8859-1 → "cafÃ©"
        $this->assertSame("caf\xC3\x83\xC2\xA9", Utf8Util::utf8Encode("caf\xC3\xA9"));
    }
}
