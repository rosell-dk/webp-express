<?php

namespace WebPExpress;

/**
 * UTF-8 utilities that work on PHP 5.6 without any extensions.
 *
 * Background (#642): the plugin used the native utf8_encode() to make
 * conversion results safe for json_encode(), which returns false when a
 * string is not valid UTF-8 (eg a filename in the filesystem encoding).
 * utf8_encode() is deprecated since PHP 8.2 — logging a deprecation warning
 * on every AJAX convert request — and is removed in PHP 9.
 *
 * This class provides two extension-free replacements:
 *
 * - isValidUtf8(): tests whether a string is valid UTF-8, so callers can
 *   leave already-valid strings untouched instead of double-encoding them.
 * - utf8Encode(): a byte-for-byte drop-in replacement for utf8_encode().
 *
 * Neither method requires mbstring or iconv, which are not guaranteed to be
 * available on all hosts. Both are PHP 5.6-compatible (todo 001).
 *
 * @see https://github.com/rosell-dk/webp-express/issues/642
 */
class Utf8Util
{

    /**
     * Test whether a string is valid UTF-8.
     *
     * Uses preg_match() with the /u (PCRE_UTF8) modifier and an empty
     * pattern: PCRE validates the subject as UTF-8 before matching, and
     * preg_match() returns false when the subject is not valid UTF-8.
     * On a valid subject the empty pattern matches exactly once, so a
     * return value of 1 means "valid UTF-8". This rejects overlong
     * encodings, UTF-16 surrogates, code points above U+10FFFF, truncated
     * sequences and stray continuation bytes.
     *
     * This works on every PHP version and needs no extensions, unlike
     * mb_check_encoding(). ASCII (including NUL bytes) is valid UTF-8.
     *
     * Typical usage — only re-encode strings that are not already UTF-8:
     *
     *     if (!Utf8Util::isValidUtf8($string)) {
     *         $string = Utf8Util::utf8Encode($string);
     *     }
     *
     * @param  string  $string  The string to test.
     * @return bool  True if the string is valid UTF-8, false otherwise.
     */
    public static function isValidUtf8($string)
    {
        return (preg_match('//u', $string) === 1);
    }

    /**
     * Convert a string in an unknown encoding to valid UTF-8.
     *
     * Already valid UTF-8 is returned untouched (important: converting it
     * again would double-encode it). Otherwise the best available guess is
     * used: mbstring's detected encoding, then Windows-1252 (the usual
     * filesystem encoding on Windows), then ISO-8859-1 via utf8Encode().
     *
     * This is the conversion the bulk listing has always applied to
     * filenames before putting them in JSON. It lives here so the listing
     * and the bulk job share it.
     *
     * @param  string  $string
     * @return string  Valid UTF-8.
     */
    public static function toValidUtf8($string)
    {
        if (self::isValidUtf8($string)) {
            return $string;
        }

        if (function_exists('mb_convert_encoding')) {
            $encoding = mb_detect_encoding($string, mb_detect_order(), true);
            if ($encoding) {
                return mb_convert_encoding($string, 'UTF-8', $encoding);
            }
            return mb_convert_encoding($string, 'UTF-8', 'Windows-1252');
        }

        if (function_exists('iconv')) {
            // iconv fails on bytes undefined in CP1252 (eg 0x81);
            // fall back to the ISO-8859-1 mapping in that case.
            $converted = @iconv('CP1252', 'UTF-8', $string);
            if ($converted !== false) {
                return $converted;
            }
        }

        return self::utf8Encode($string);
    }

    /**
     * Convert an ISO-8859-1 (Latin-1) string to UTF-8.
     *
     * Drop-in replacement for the native utf8_encode(), which is deprecated
     * since PHP 8.2 and removed in PHP 9. The behaviour is identical:
     * bytes 0x00-0x7F (ASCII) are passed through unchanged, and each byte
     * 0x80-0xFF is expanded into the two-byte UTF-8 sequence for the code
     * point U+0080-U+00FF. The conversion can never fail and needs no
     * extensions.
     *
     * Caveats (inherited from utf8_encode()):
     *
     * - The input is ASSUMED to be ISO-8859-1. The method is not idempotent:
     *   feeding it a string that is already UTF-8 double-encodes it
     *   ("café" becomes "cafÃ©"). Guard with isValidUtf8() first.
     * - Windows-1252 text (eg filenames from Windows) is mostly, but not
     *   fully, ISO-8859-1 compatible: bytes 0x80-0x9F are printable
     *   characters in Windows-1252 (smart quotes, euro sign, ...) but C1
     *   control characters in ISO-8859-1. Like utf8_encode(), this method
     *   maps them to U+0080-U+009F. When mbstring or iconv is available and
     *   a Windows-1252 guess is acceptable, converting from Windows-1252
     *   instead gives better results for such text (see BulkConvert).
     *
     * @param  string  $string  The ISO-8859-1 encoded string to convert.
     * @return string  The UTF-8 encoded string.
     */
    public static function utf8Encode($string)
    {
        $result = '';
        $length = strlen($string);
        for ($i = 0; $i < $length; $i++) {
            $byte = ord($string[$i]);
            if ($byte < 0x80) {
                // ASCII: identical in UTF-8
                $result .= $string[$i];
            } else {
                // U+0080-U+00FF in UTF-8 is two bytes:
                // 110xxxxx 10xxxxxx, where the x's are the 8 input bits
                $result .= chr(0xC0 | ($byte >> 6)) . chr(0x80 | ($byte & 0x3F));
            }
        }
        return $result;
    }
}
