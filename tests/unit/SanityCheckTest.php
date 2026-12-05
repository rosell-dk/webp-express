<?php

namespace WebPExpressTests;

use PHPUnit\Framework\TestCase;
use WebPExpress\SanityCheck;
use WebPExpress\SanityException;

class SanityCheckTest extends TestCase
{
    private $previousErrorLog;
    private $logFile;
    private $serverBackup;

    protected function setUp(): void
    {
        // SanityCheck::fail() calls error_log(). Send it to a temp file to keep test output clean.
        $this->logFile = tempnam(sys_get_temp_dir(), 'we-test-');
        $this->previousErrorLog = ini_set('error_log', $this->logFile);
        $this->serverBackup = $_SERVER;
        unset($_SERVER['SERVER_SOFTWARE']);   // isOnMicrosoft() looks at it
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        @unlink($this->logFile);
    }

    private function pretendToBeOnMicrosoft()
    {
        $_SERVER['SERVER_SOFTWARE'] = 'Microsoft-IIS/10.0';
    }

    private function skipIfWindows()
    {
        if (in_array(PHP_OS, ['WINNT', 'WIN32', 'INTERIX', 'UWIN', 'UWIN-W7'], true)) {
            $this->markTestSkipped('Behaviour differs when running on Windows.');
        }
    }

    // ---- noStreamWrappers ----

    /**
     * @dataProvider wrapperProvider
     */
    public function testNoStreamWrappersRejectsWrappers($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::noStreamWrappers($input);
    }

    /**
     * @dataProvider wrapperProvider
     */
    public function testPathRejectsWrappers($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::path($input);
    }

        // ---- mustBeString ----

    public function testMustBeStringReturnsStrings()
    {
        $this->assertSame('abc', SanityCheck::mustBeString('abc'));
        $this->assertSame('', SanityCheck::mustBeString(''));
    }

    /**
     * @dataProvider nonStringProvider
     */
    public function testMustBeStringRejectsNonStrings($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::mustBeString($input);
    }

    public function nonStringProvider()
    {
        return ['int' => [123], 'float' => [1.5], 'bool' => [true]];
    }

    // Expected to FAIL: fail() concatenates the input into the log line, which raises
    // "Array to string conversion" before the exception is thrown.
    public function testMustBeStringRejectsArrays()
    {
        $this->expectException(SanityException::class);
        SanityCheck::mustBeString(['a']);
    }

    // ---- noNUL ----

    public function testNoNULAllowsCleanStrings()
    {
        $this->assertSame('abc', SanityCheck::noNUL('abc'));
    }

    public function testNoNULRejectsNUL()
    {
        $this->expectException(SanityException::class);
        $this->expectExceptionMessage('NUL character is not allowed');
        SanityCheck::noNUL('a' . chr(0) . 'b');
    }

    public function testNoNULUsesCustomMessage()
    {
        $this->expectException(SanityException::class);
        $this->expectExceptionMessage('Custom message');
        SanityCheck::noNUL('a' . chr(0) . 'b', 'Custom message');
    }

    public function testNoNULRejectsNonStrings()
    {
        $this->expectException(SanityException::class);
        SanityCheck::noNUL(123);
    }

    // ---- noControlChars ----

    /**
     * @dataProvider controlCharProvider
     */
    public function testNoControlCharsRejects($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::noControlChars($input);
    }

    public function controlCharProvider()
    {
        return [
            'NUL'                  => ['a' . chr(0) . 'b'],
            'tab'                  => ["a\tb"],
            'line feed'            => ["a\nb"],
            'carriage return'      => ["a\rb"],
            'trailing line feed'   => ["abc\n"],
            'SOH (0x01)'           => [chr(1)],
            'unit separator (0x1f)' => ['a' . chr(31) . 'b'],
        ];
    }

    /**
     * @dataProvider printableProvider
     */
    public function testNoControlCharsAllowsPrintable($input)
    {
        $this->assertSame($input, SanityCheck::noControlChars($input));
    }

    public function printableProvider()
    {
        return [
            'plain'         => ['abc'],
            'space (0x20)'  => ['a b'],
            'danish letters' => ['blåbærgrød.jpg'],
            'empty string'  => [''],
        ];
    }

    // ---- notEmpty ----

    /**
     * @dataProvider emptyProvider
     */
    public function testNotEmptyRejectsEmpty($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::notEmpty($input);
    }

    public function emptyProvider()
    {
        return [
            'empty string' => [''],
            'null'         => [null],
            'zero'         => [0],
            'false'        => [false],
            'empty array'  => [[]],
            // Characterization: PHP's empty() treats "0" as empty, so a path "0" is rejected.
            'string zero'  => ['0'],
        ];
    }

    /**
     * @dataProvider nonEmptyProvider
     */
    public function testNotEmptyAllowsNonEmpty($input)
    {
        $this->assertSame($input, SanityCheck::notEmpty($input));
    }

    public function nonEmptyProvider()
    {
        return ['letter' => ['a'], 'space' => [' '], 'double zero' => ['00'], 'array' => [[0]]];
    }

    // ---- noDirectoryTraversal ----

    /**
     * @dataProvider traversalProvider
     */
    public function testNoDirectoryTraversalRejects($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::noDirectoryTraversal($input);
    }

    public function traversalProvider()
    {
        return [
            'leading ../'            => ['../x.jpg'],
            'middle /../'            => ['a/../b'],
            'absolute with ../'      => ['/var/www/../etc/passwd'],
            // Expected to FAIL (not detected today):
            'trailing /..'           => ['a/..'],
            'absolute trailing /..'  => ['/var/www/..'],
            'just ..'                => ['..'],
            'backslash ..\\'         => ['..\\x'],
            'backslash in middle'    => ['a\\..\\b'],
        ];
    }

    /**
     * @dataProvider noTraversalProvider
     */
    public function testNoDirectoryTraversalAllows($input)
    {
        $this->assertSame($input, SanityCheck::noDirectoryTraversal($input));
    }

    public function noTraversalProvider()
    {
        return [
            'plain'                 => ['a/b/c.jpg'],
            'absolute'              => ['/var/www/a.jpg'],
            'two dots inside name'  => ['a..b'],
            'two dots in dir name'  => ['/var/www/my..dir/a.jpg'],
            'dots in filename'      => ['file..jpg'],
            'hidden-style name'     => ['..hidden/a.jpg'],
        ];
    }

    // ---- path, pathDirectoryTraversalAllowed, pathWithoutDirectoryTraversal ----

    public function testPathReturnsCleanPathsUnchanged()
    {
        $this->assertSame('/var/www/a.jpg', SanityCheck::path('/var/www/a.jpg'));
        $this->assertSame('wp-content/uploads/a.jpg', SanityCheck::path('wp-content/uploads/a.jpg'));
    }

    public function testPathRejectsEmpty()
    {
        $this->expectException(SanityException::class);
        SanityCheck::path('');
    }

    public function testPathRejectsTraversal()
    {
        $this->expectException(SanityException::class);
        SanityCheck::path('/var/www/../etc/passwd');
    }

    public function testPathWithoutDirectoryTraversalRejectsTraversal()
    {
        $this->expectException(SanityException::class);
        SanityCheck::pathWithoutDirectoryTraversal('../x.jpg');
    }

    public function testPathDirectoryTraversalAllowedAcceptsTraversal()
    {
        $this->assertSame('../x.jpg', SanityCheck::pathDirectoryTraversalAllowed('../x.jpg'));
    }

    public function testPathDirectoryTraversalAllowedStillRejectsWrappers()
    {
        $this->expectException(SanityException::class);
        SanityCheck::pathDirectoryTraversalAllowed('phar://a.phar/x');
    }

    public function testPathDirectoryTraversalAllowedStillRejectsControlChars()
    {
        $this->expectException(SanityException::class);
        SanityCheck::pathDirectoryTraversalAllowed("a\nb");
    }

    // ---- absPath (no filesystem access) ----

    public function testAbsPathAcceptsPathStartingWithSlash()
    {
        $this->assertSame('/var/www/a.jpg', SanityCheck::absPath('/var/www/a.jpg'));
    }

    public function testAbsPathRejectsBareFilename()
    {
        $this->expectException(SanityException::class);
        SanityCheck::absPath('a.jpg');
    }

    public function testAbsPathRejectsRelativePathWithSlashOnNonWindows()
    {
        $this->skipIfWindows();
        $this->expectException(SanityException::class);
        SanityCheck::absPath('wp-content/uploads/a.jpg');
    }

    public function testAbsPathRejectsDriveLetterOnNonWindows()
    {
        $this->skipIfWindows();
        $this->expectException(SanityException::class);
        SanityCheck::absPath('C:\\Users\\a.jpg');
    }

    public function testAbsPathRejectsTraversal()
    {
        $this->expectException(SanityException::class);
        SanityCheck::absPath('/var/www/../etc/passwd');
    }

    public function testAbsPathRejectsWrappers()
    {
        $this->expectException(SanityException::class);
        SanityCheck::absPath('php://filter/resource=x');
    }

    /**
     * @dataProvider windowsAbsolutePathProvider
     */
    public function testAbsPathAcceptsDriveLettersOnMicrosoft($input)
    {
        $this->pretendToBeOnMicrosoft();
        $this->assertSame($input, SanityCheck::absPath($input));
    }

    public function windowsAbsolutePathProvider()
    {
        return [
            'C backslash'  => ['C:\\Users\\a.jpg'],
            'D backslash'  => ['D:\\x'],
            'C slash'      => ['C:/Users/a.jpg'],
            // Expected to FAIL today (only A-Z is accepted):
            'lowercase c'  => ['c:\\Users\\a.jpg'],
        ];
    }

    /**
     * @dataProvider windowsRelativePathProvider
     */
    public function testAbsPathRejectsRelativePathsOnMicrosoft($input)
    {
        $this->pretendToBeOnMicrosoft();
        $this->expectException(SanityException::class);
        SanityCheck::absPath($input);
    }

    public function windowsRelativePathProvider()
    {
        return [
            'bare filename'            => ['a.jpg'],
            'relative with backslash'  => ['wp-content\\uploads\\a.jpg'],
            // Expected to FAIL today (any string containing "/" is accepted):
            'relative with slash'      => ['wp-content/uploads/a.jpg'],
        ];
    }

    // ---- pregMatch ----

    public function testPregMatchReturnsInputWhenMatching()
    {
        $this->assertSame('abc', SanityCheck::pregMatch('#^[a-z]+$#', 'abc'));
    }

    public function testPregMatchRejectsNonMatching()
    {
        $this->expectException(SanityException::class);
        SanityCheck::pregMatch('#^[a-z]+$#', 'ABC');
    }

    public function testPregMatchRejectsNULEvenWhenPatternMatches()
    {
        $this->expectException(SanityException::class);
        SanityCheck::pregMatch('#abc#', 'abc' . chr(0));
    }

    public function testPregMatchRejectsNonStrings()
    {
        $this->expectException(SanityException::class);
        SanityCheck::pregMatch('#1#', 123);
    }

    // ---- isJSONArray / isJSONObject ----

    /**
     * @dataProvider jsonArrayProvider
     */
    public function testIsJSONArrayAccepts($input)
    {
        $this->assertSame($input, SanityCheck::isJSONArray($input));
    }

    public function jsonArrayProvider()
    {
        return ['empty array' => ['[]'], 'numbers' => ['[1,2]'], 'objects' => ['[{"a":1}]']];
    }

    /**
     * @dataProvider notJsonArrayProvider
     */
    public function testIsJSONArrayRejects($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::isJSONArray($input);
    }

    public function notJsonArrayProvider()
    {
        return [
            'empty string'    => [''],
            'truncated'       => ['[1,'],
            'object'          => ['{"a":1}'],
            'plain text'      => ['abc'],
            'leading space'   => [' [1]'],
            'quoted'          => ['"[1]"'],
            'null'            => ['null'],
            'with NUL'        => ['[1]' . chr(0)],
        ];
    }

    /**
     * @dataProvider jsonObjectProvider
     */
    public function testIsJSONObjectAccepts($input)
    {
        $this->assertSame($input, SanityCheck::isJSONObject($input));
    }

    public function jsonObjectProvider()
    {
        return ['empty object' => ['{}'], 'one key' => ['{"a":1}'], 'nested' => ['{"a":{"b":[1]}}']];
    }

    /**
     * @dataProvider notJsonObjectProvider
     */
    public function testIsJSONObjectRejects($input)
    {
        $this->expectException(SanityException::class);
        SanityCheck::isJSONObject($input);
    }

    public function notJsonObjectProvider()
    {
        return [
            'empty string'   => [''],
            'truncated'      => ['{"a":'],
            'array'          => ['[1]'],
            'plain text'     => ['abc'],
            'leading space'  => [' {"a":1}'],
            'null'           => ['null'],
            'with NUL'       => ['{}' . chr(0)],
        ];
    }

    public function wrapperProvider()
    {
        return [
            'php'                  => ['php://filter/resource=x'],
            'phar'                 => ['phar://a.phar/x'],
            'file'                 => ['file:///etc/passwd'],
            'zip'                  => ['zip://a.zip#x'],
            'glob'                 => ['glob://*'],
            'dotted: compress.zlib' => ['compress.zlib:///etc/hostname'],
            'dotted: ssh2.sftp'    => ['ssh2.sftp://user@host/x'],
            'wrapper with dash'    => ['a-b://x'],
            'wrapper with plus'    => ['a+b://x'],
            'NUL inside wrapper'   => ['ph' . chr(0) . 'ar://x'],
            'data without slashes'     => ['data:text/plain,hello'],
            'data uppercase'           => ['DATA:text/plain,x'],
            'data with slashes'        => ['data://text/plain,x'],
        ];
    }

    /**
     * @dataProvider harmlessProvider
     */
    public function testNoStreamWrappersAllowsHarmlessInput($input)
    {
        $this->assertSame($input, SanityCheck::noStreamWrappers($input));
    }

    public function harmlessProvider()
    {
        return [
            'absolute path'          => ['/var/www/a.jpg'],
            'relative path'          => ['wp-content/uploads/a.jpg'],
            'bare filename'          => ['a.jpg'],
            'dots in directory'      => ['/var/www/my.dir/a.jpg'],
            'windows path'           => ['C:\\Users\\a.jpg'],
            'single slash'           => ['http:/example.com'],
            'wrapper not at start'   => ['/var/www/a://b'],
        ];
    }
}