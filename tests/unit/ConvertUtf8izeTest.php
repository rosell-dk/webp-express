<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\Convert;
use WebPExpress\Utf8Util;

/**
 * Regression tests for Convert::utf8ize() (#642).
 *
 * utf8ize() makes the AJAX convert result safe for json_encode(), which
 * returns false on invalid UTF-8. It must convert strings that are not
 * valid UTF-8 (eg filenames in the filesystem encoding) — but it must
 * leave strings that are already UTF-8 untouched. The original
 * implementation applied utf8_encode() unconditionally, double-encoding
 * every non-ASCII UTF-8 string ("café" became "cafÃ©"), and raised a
 * deprecation warning on PHP 8.2+.
 *
 * The method is private static; it is invoked through reflection. No
 * WordPress bootstrap is needed — utf8ize() itself calls no WP functions.
 *
 * @covers \WebPExpress\Convert::utf8ize
 */
class ConvertUtf8izeTest extends TestCase
{
    private static function utf8ize($value)
    {
        $method = new \ReflectionMethod('WebPExpress\Convert', 'utf8ize');
        $method->setAccessible(true);
        return $method->invoke(null, $value);
    }

    // ---- valid UTF-8 must pass through untouched ----

    /**
     * @dataProvider validUtf8Provider
     */
    public function testUtf8izeLeavesValidUtf8Untouched($input)
    {
        $this->assertSame($input, self::utf8ize($input));
    }

    public function validUtf8Provider()
    {
        return [
            'ascii'                     => ['image.jpg'],
            'empty string'              => [''],
            'utf-8 café'                => ["caf\xC3\xA9"],
            'utf-8 emoji'               => ["\xF0\x9F\x98\x80"],
            'utf-8 CJK'                 => ["\xE6\x97\xA5\xE6\x9C\xAC\xE8\xAA\x9E"],
            'mixed ascii and multibyte' => ["uploads/\xC3\xA9l\xC3\xA8ve-\xF0\x9F\x98\x80.jpg"],
        ];
    }

    // ---- invalid UTF-8 must be converted ----

    public function testUtf8izeConvertsLatin1ToUtf8()
    {
        // 0xE9 / 0xE8 are "é" / "è" in ISO-8859-1, Windows-1252 and CP1252
        // alike, so the expectation holds for every fallback path.
        $this->assertSame("caf\xC3\xA9", self::utf8ize("caf\xE9"));
        $this->assertSame("\xC3\xA9l\xC3\xA8ve.jpg", self::utf8ize("\xE9l\xE8ve.jpg"));
    }

    public function testUtf8izeConvertsWindows1252SmartQuotes()
    {
        if (!function_exists('mb_convert_encoding') && !function_exists('iconv')) {
            $this->markTestSkipped('Neither mbstring nor iconv is available');
        }
        // 0x93 / 0x94 are curly double quotes in Windows-1252
        $this->assertSame("\xE2\x80\x9Cx\xE2\x80\x9D", self::utf8ize("\x93x\x94"));
    }

    public function testUtf8izeResultIsAlwaysJsonEncodable()
    {
        $inputs = [
            "caf\xE9",
            implode('', array_map('chr', range(0, 255))),
            ["path" => "dir/\x93file\x94.jpg", "msg" => "\xFF\xFE"],
        ];
        foreach ($inputs as $input) {
            $result = self::utf8ize($input);
            $this->assertNotFalse(json_encode($result));
        }
    }

    // ---- structure and non-string values ----

    public function testUtf8izeRecursesIntoArraysAndPreservesNonStrings()
    {
        $input = [
            'success' => true,
            'count' => 42,
            'ratio' => 0.5,
            'nothing' => null,
            'utf8' => "caf\xC3\xA9",
            'latin1' => "caf\xE9",
            'nested' => [
                'list' => ["\xE9l\xE8ve.jpg", "ok.jpg"],
                'flag' => false,
            ],
        ];
        $expected = [
            'success' => true,
            'count' => 42,
            'ratio' => 0.5,
            'nothing' => null,
            'utf8' => "caf\xC3\xA9",
            'latin1' => "caf\xC3\xA9",
            'nested' => [
                'list' => ["\xC3\xA9l\xC3\xA8ve.jpg", "ok.jpg"],
                'flag' => false,
            ],
        ];
        $this->assertSame($expected, self::utf8ize($input));
    }

    /**
     * The converted output must itself be valid UTF-8.
     */
    public function testUtf8izeOutputIsValidUtf8()
    {
        $result = self::utf8ize(["a" => "\xE9", "b" => "\x93x\x94", "c" => "d\xE9j\xE0"]);
        foreach ($result as $string) {
            $this->assertTrue(Utf8Util::isValidUtf8($string));
        }
    }
}
